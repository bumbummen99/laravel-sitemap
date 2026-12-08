<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\SitemapIndex;
use Spatie\Sitemap\Tags\Sitemap as SitemapTag;

/** @phpstan-import-type RenderedEntry from SitemapEntryResult */
class SitemapRenderer
{
    private const int MAX_SITEMAP_ITEMS = 50000;

    private const string CHUNK_INDEX_PLACEHOLDER = 'SITEMAPINDEXTOKEN';

    public function __construct(private LaravelSitemap $laravelSitemap) {}

    /** @return array<string, string> XML documents keyed by filename. */
    public function render(): array
    {
        $results = [];
        $deployment = DeploymentTimestamp::get();
        $options = $this->renderOptions();

        foreach ($this->laravelSitemap->entries() as $entry) {
            $results[] = $this->renderEntry($entry, $deployment);
        }

        return $this->renderResults($results, $options);
    }

    /**
     * Prepare URL fragments for persistence so later builds can reuse them without loading models.
     *
     * @return RenderedEntry
     */
    public function renderEntry(SitemapEntrySource $entry, ?CarbonInterface $deployment = null): array
    {
        $deployment ??= DeploymentTimestamp::get();
        $lastModified = $entry->getLastModificationDate($deployment);
        $sitemap = Sitemap::create();
        $urls = [];
        $seenUrls = [];

        foreach ($entry->urls($deployment) as $url) {
            if (isset($seenUrls[$url->url])) {
                continue;
            }

            $seenUrls[$url->url] = true;
            $urls[] = $url->url;
            $sitemap->add($url);
        }

        preg_match_all('~<url>.*?</url>~s', $sitemap->render(), $matches);

        if (count($matches[0]) !== count($urls)) {
            throw new RuntimeException('Unable to persist rendered URLs for '.$entry::class.'.');
        }

        $urlData = [];

        foreach ($urls as $index => $url) {
            $urlData[] = [
                'url' => $url,
                'xml' => '    '.$matches[0][$index]."\n",
            ];
        }

        return [
            'entry_key' => self::entryKey($entry),
            'last_modified_at' => $lastModified->format(DATE_ATOM),
            'url_data' => json_encode($urlData, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Assemble XML files in entry order, keeping the first occurrence of each URL.
     *
     * @param  list<RenderedEntry>  $results
     * @param  array{max_tags_per_sitemap: int, stylesheet_url: ?string, chunk_url_template: string}|null  $options
     * @return array<string, string>
     */
    public function renderResults(array $results, ?array $options = null): array
    {
        $options ??= $this->renderOptions();
        $maxTagsPerSitemap = $options['max_tags_per_sitemap'];
        $stylesheetUrl = $options['stylesheet_url'];
        $urlData = $this->uniqueUrlFragments($results);
        $urls = $urlData['fragments'];
        $urlCount = count($urls);

        if ($urlCount <= $maxTagsPerSitemap) {
            return ['sitemap.xml' => $this->renderUrlFragments(array_column($urls, 'xml'), $stylesheetUrl)];
        }

        $sitemaps = [];
        $sitemapIndex = SitemapIndex::create();

        for ($offset = 0, $chunkIndex = 0; $offset < $urlCount; $offset += $maxTagsPerSitemap, $chunkIndex++) {
            if ($chunkIndex >= self::MAX_SITEMAP_ITEMS) {
                throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
            }

            $chunk = array_slice($urls, $offset, $maxTagsPerSitemap);
            $sitemaps["sitemap_{$chunkIndex}.xml"] = $this->renderUrlFragments(
                array_column($chunk, 'xml'),
                $stylesheetUrl,
            );
            $lastModified = $chunk[0]['entryModifiedAt'];

            // Index dates include page changes such as deletions, not just surviving URLs' dates.
            foreach ($chunk as $item) {
                $lastModified = $lastModified->max($item['entryModifiedAt']);
            }

            if ($urlData['unrepresentedEntryModifiedAt'] !== null) {
                $lastModified = $lastModified->max($urlData['unrepresentedEntryModifiedAt']);
            }

            $sitemapIndex->add(
                SitemapTag::create(str_replace(self::CHUNK_INDEX_PLACEHOLDER, (string) $chunkIndex, $options['chunk_url_template']))
                    ->setLastModificationDate($lastModified),
            );
        }

        $sitemaps['sitemap.xml'] = $this->addStylesheet($sitemapIndex->render(), $stylesheetUrl);

        return $sitemaps;
    }

    /**
     * Recreate the published files from stored results and options, not current configuration.
     *
     * @return array<string, string>|null
     */
    public function restoreSnapshot(): ?array
    {
        $snapshot = DB::transaction(fn (): ?array => $this->loadSnapshot());

        if ($snapshot === null) {
            return null;
        }

        return $this->renderResults($snapshot['results'], $snapshot['options']);
    }

    /**
     * Read the manifest and all its results from one database snapshot.
     *
     * @return array{
     *     results: list<RenderedEntry>,
     *     options: array{max_tags_per_sitemap: int, stylesheet_url: ?string, chunk_url_template: string}
     * }|null
     */
    private function loadSnapshot(): ?array
    {
        // Generation takes this lock before changing results, keeping the manifest and rows consistent.
        $snapshot = SitemapSnapshot::query()->useWritePdo()->lockForUpdate()->find(1);

        if ($snapshot === null) {
            return null;
        }

        $entryKeys = json_decode($snapshot->entry_keys, true, flags: JSON_THROW_ON_ERROR);
        $options = json_decode($snapshot->render_options, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($entryKeys) || ! array_is_list($entryKeys) || $entryKeys === []) {
            throw new RuntimeException('The persisted sitemap snapshot has no entry manifest.');
        }

        foreach ($entryKeys as $entryKey) {
            if (! is_string($entryKey)) {
                throw new RuntimeException('The persisted sitemap snapshot has an invalid entry manifest.');
            }
        }

        $stylesheetUrl = $options['stylesheet_url'] ?? null;

        if (! is_array($options)
            || ! is_int($options['max_tags_per_sitemap'] ?? null)
            || $options['max_tags_per_sitemap'] < 1
            || $options['max_tags_per_sitemap'] > self::MAX_SITEMAP_ITEMS
            || ! is_string($options['chunk_url_template'] ?? null)
            || ! str_contains($options['chunk_url_template'], self::CHUNK_INDEX_PLACEHOLDER)
            || ($stylesheetUrl !== null && ! is_string($stylesheetUrl))) {
            throw new RuntimeException('The persisted sitemap snapshot has invalid render options.');
        }

        return [
            'results' => SitemapEntryResult::loadInManifestOrder($entryKeys),
            'options' => [
                'max_tags_per_sitemap' => $options['max_tags_per_sitemap'],
                'stylesheet_url' => $stylesheetUrl,
                'chunk_url_template' => $options['chunk_url_template'],
            ],
        ];
    }

    public static function entryKey(SitemapEntrySource $entry): string
    {
        return hash('sha256', $entry::class);
    }

    /**
     * @return array{max_tags_per_sitemap: int, stylesheet_url: ?string, chunk_url_template: string}
     */
    public function renderOptions(): array
    {
        return [
            'max_tags_per_sitemap' => $this->maxTagsPerSitemap(),
            'stylesheet_url' => $this->stylesheetUrl(),
            'chunk_url_template' => route('sitemap.chunk', ['index' => self::CHUNK_INDEX_PLACEHOLDER]),
        ];
    }

    /**
     * @param  list<RenderedEntry>  $results
     * @return array{
     *     fragments: list<array{xml: string, entryModifiedAt: CarbonInterface}>,
     *     unrepresentedEntryModifiedAt: CarbonInterface|null
     * }
     */
    private function uniqueUrlFragments(array $results): array
    {
        $fragments = [];
        $seenUrls = [];
        $unrepresentedEntryModifiedAt = null;

        foreach ($results as $result) {
            $entryModifiedAt = $result['last_modified_at'] === null
                ? DeploymentTimestamp::get()
                : Carbon::parse($result['last_modified_at']);
            $storedUrls = json_decode($result['url_data'], true, flags: JSON_THROW_ON_ERROR);
            $entryHasUniqueUrl = false;

            if (! is_array($storedUrls)) {
                throw new RuntimeException("Invalid stored sitemap result for {$result['entry_key']}.");
            }

            foreach ($storedUrls as $item) {
                if (! is_array($item) || ! is_string($item['url'] ?? null) || ! is_string($item['xml'] ?? null)) {
                    throw new RuntimeException("Invalid stored URL data for {$result['entry_key']}.");
                }

                if (isset($seenUrls[$item['url']])) {
                    continue;
                }

                $seenUrls[$item['url']] = true;
                $entryHasUniqueUrl = true;
                $fragments[] = ['xml' => $item['xml'], 'entryModifiedAt' => $entryModifiedAt];
            }

            if (! $entryHasUniqueUrl) {
                $unrepresentedEntryModifiedAt = $unrepresentedEntryModifiedAt === null
                    ? $entryModifiedAt
                    : $unrepresentedEntryModifiedAt->max($entryModifiedAt);
            }
        }

        return [
            'fragments' => $fragments,
            'unrepresentedEntryModifiedAt' => $unrepresentedEntryModifiedAt,
        ];
    }

    /** @param list<string> $fragments */
    private function renderUrlFragments(array $fragments, ?string $stylesheetUrl): string
    {
        $xml = Sitemap::create()->render();

        if ($fragments !== []) {
            $urlSetStart = strpos($xml, '<urlset ');
            $bodyStart = $urlSetStart === false ? false : strpos($xml, ">\n", $urlSetStart);
            $urlSetEnd = strrpos($xml, '</urlset>');

            if ($bodyStart === false || $urlSetEnd === false) {
                throw new LogicException('Rendered sitemap XML is missing its URL set.');
            }

            $bodyStart += 2;
            $xml = substr($xml, 0, $bodyStart).implode('', $fragments).substr($xml, $urlSetEnd);
        }

        return $this->addStylesheet($xml, $stylesheetUrl);
    }

    private function addStylesheet(string $xml, ?string $stylesheetUrl): string
    {
        if ($stylesheetUrl === null) {
            return $xml;
        }

        $declarationEnd = strpos($xml, '?>');

        if ($declarationEnd === false) {
            throw new LogicException('Rendered sitemap XML is missing its declaration.');
        }

        $stylesheet = sprintf(
            '<?xml-stylesheet type="text/xsl" href="%s"?>',
            htmlspecialchars($stylesheetUrl, ENT_QUOTES | ENT_XML1, 'UTF-8'),
        );

        return substr($xml, 0, $declarationEnd + 2)."\n".$stylesheet.substr($xml, $declarationEnd + 2);
    }

    private function maxTagsPerSitemap(): int
    {
        $maxTagsPerSitemap = config('laravel-sitemap.max_tags_per_sitemap', self::MAX_SITEMAP_ITEMS);

        if (! is_int($maxTagsPerSitemap) || $maxTagsPerSitemap < 1 || $maxTagsPerSitemap > self::MAX_SITEMAP_ITEMS) {
            throw new LogicException('The maximum number of URLs per sitemap must be between 1 and 50000.');
        }

        return $maxTagsPerSitemap;
    }

    private function stylesheetUrl(): ?string
    {
        $stylesheetUrl = config('laravel-sitemap.stylesheet_url');

        if ($stylesheetUrl !== null && ! is_string($stylesheetUrl)) {
            throw new LogicException('The sitemap stylesheet URL must be a string or null.');
        }

        return $stylesheetUrl;
    }
}
