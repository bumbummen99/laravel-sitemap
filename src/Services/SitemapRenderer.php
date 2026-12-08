<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonImmutable;
use LogicException;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use Spatie\Sitemap\SitemapIndex;
use Spatie\Sitemap\Tags\Sitemap as SitemapTag;

/** @phpstan-import-type RenderedEntry from SitemapEntryResult */
class SitemapRenderer
{
    /**
     * Prepare URL fragments for persistence so later builds can reuse them without loading models.
     *
     * @return RenderedEntry
     */
    public function renderEntry(SitemapEntry $entry, CarbonImmutable $deployment): array
    {
        $lastModifiedAt = $entry->getLastModificationDate($deployment)->format(DATE_ATOM);
        $fragments = [];
        $seenUrls = [];

        foreach ($entry->urls($deployment) as $tag) {
            $url = $tag->url;

            if (isset($seenUrls[$url])) {
                continue;
            }

            $seenUrls[$url] = true;
            $xml = trim($this->renderView('sitemap::'.$tag->getType(), ['tag' => $tag]));

            if (! str_starts_with($xml, '<url>') || ! str_ends_with($xml, '</url>')) {
                throw new RuntimeException('Expected a sitemap URL fragment for '.$entry::class.'.');
            }

            $fragments[] = [
                'url' => $url,
                'xml' => '    '.$xml."\n",
            ];
        }

        return [
            'entry_key' => self::entryKey($entry),
            'last_modified_at' => $lastModifiedAt,
            'url_data' => json_encode($fragments, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Assemble XML files in entry order, keeping the first occurrence of each URL.
     *
     * @param  list<RenderedEntry>  $results
     * @return array<string, string>
     */
    public function assemble(array $results, SitemapRenderOptions $options): array
    {
        $maxTagsPerSitemap = $options->maxTagsPerSitemap;
        $stylesheetUrl = $options->stylesheetUrl;
        ['fragments' => $urls, 'unrepresentedEntryModifiedAt' => $unrepresentedEntryModifiedAt] = $this->uniqueUrlFragments($results);
        $urlCount = count($urls);

        if ($urlCount <= $maxTagsPerSitemap) {
            return ['sitemap.xml' => $this->renderUrlSet(array_column($urls, 'xml'), $stylesheetUrl)];
        }

        $sitemaps = [];
        $sitemapIndex = SitemapIndex::create();

        for ($offset = 0, $chunkIndex = 0; $offset < $urlCount; $offset += $maxTagsPerSitemap, $chunkIndex++) {
            if ($chunkIndex >= SitemapRenderOptions::MAX_SITEMAP_ITEMS) {
                throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
            }

            $chunk = array_slice($urls, $offset, $maxTagsPerSitemap);
            $sitemaps["sitemap_{$chunkIndex}.xml"] = $this->renderUrlSet(
                array_column($chunk, 'xml'),
                $stylesheetUrl,
            );
            $lastModified = $chunk[0]['entryModifiedAt'];

            // Index dates include page changes such as deletions, not just surviving URLs' dates.
            foreach ($chunk as $item) {
                $lastModified = $lastModified->max($item['entryModifiedAt']);
            }

            if ($unrepresentedEntryModifiedAt !== null) {
                $lastModified = $lastModified->max($unrepresentedEntryModifiedAt);
            }

            $sitemapIndex->add(
                SitemapTag::create($options->chunkUrl($chunkIndex))
                    ->setLastModificationDate($lastModified),
            );
        }

        $sitemaps['sitemap.xml'] = $this->addStylesheet($sitemapIndex->render(), $stylesheetUrl);

        return $sitemaps;
    }

    public static function entryKey(SitemapEntry $entry): string
    {
        return hash('sha256', $entry::class);
    }

    /**
     * @param  list<RenderedEntry>  $results
     * @return array{
     *     fragments: list<array{xml: string, entryModifiedAt: CarbonImmutable}>,
     *     unrepresentedEntryModifiedAt: CarbonImmutable|null
     * }
     */
    private function uniqueUrlFragments(array $results): array
    {
        $fragments = [];
        $seenUrls = [];
        $unrepresentedEntryModifiedAt = null;

        foreach ($results as $result) {
            $entryModifiedAt = CarbonImmutable::createFromFormat(DATE_ATOM, $result['last_modified_at'])
                ?? throw new RuntimeException("Invalid stored modification date for {$result['entry_key']}.");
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
    private function renderUrlSet(array $fragments, ?string $stylesheetUrl): string
    {
        return $this->addStylesheet($this->renderView('laravel-sitemap::urlset', ['fragments' => $fragments]), $stylesheetUrl);
    }

    /** @param array<string, mixed> $data */
    private function renderView(string $name, array $data): string
    {
        $views = view();

        if (! $views->exists($name)) {
            throw new RuntimeException("Sitemap view {$name} is not registered.");
        }

        return $views->make($name, $data)->render();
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
}
