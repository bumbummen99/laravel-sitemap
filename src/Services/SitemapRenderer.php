<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonImmutable;
use LogicException;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;

class SitemapRenderer
{
    public function renderEntry(SitemapEntry $entry): RenderedEntry
    {
        $lastModified = $entry->getLastModificationDate();
        $lastModifiedAt = $lastModified === null ? null : CarbonImmutable::instance($lastModified)->startOfSecond();
        $urls = [];
        $seenUrls = [];

        foreach ($entry->urls() as $tag) {
            $url = $tag->url;

            if (isset($seenUrls[$url])) {
                continue;
            }

            $seenUrls[$url] = true;
            $xml = trim($this->renderView('sitemap::'.$tag->getType(), ['tag' => $tag]));

            if (! str_starts_with($xml, '<url>') || ! str_ends_with($xml, '</url>')) {
                throw new RuntimeException('Expected a sitemap URL fragment for '.$entry::class.'.');
            }

            $urls[] = ['url' => $url, 'xml' => '    '.$xml."\n"];
        }

        return new RenderedEntry($lastModifiedAt, $urls);
    }

    /**
     * Assemble XML files in entry order, keeping the first occurrence of each URL.
     *
     * @param  list<RenderedEntry>  $entries
     * @return array<string, string> XML files keyed by filename.
     */
    public function assemble(array $entries, SitemapRenderOptions $options): array
    {
        $maxTagsPerSitemap = $options->maxTagsPerSitemap;
        $maxBytesPerSitemap = $options->maxBytesPerSitemap;
        $stylesheetUrl = $options->stylesheetUrl;
        ['fragments' => $urls, 'unrepresentedEntryModifiedAt' => $unrepresentedEntryModifiedAt] = $this->uniqueUrlFragments($entries);
        $emptyUrlSet = $this->renderUrlSet([], $stylesheetUrl);

        if (strlen($emptyUrlSet) > $maxBytesPerSitemap) {
            throw new LogicException('The sitemap XML wrapper exceeds the configured byte limit.');
        }

        $chunks = $this->splitIntoChunks($urls, $maxTagsPerSitemap, $maxBytesPerSitemap, strlen($emptyUrlSet));

        if (count($chunks) <= 1) {
            return ['sitemap.xml' => $this->renderUrlSet(array_column($chunks[0] ?? [], 'xml'), $stylesheetUrl)];
        }

        $sitemaps = [];
        $indexEntries = [];

        foreach ($chunks as $chunkIndex => $chunk) {
            if ($chunkIndex >= SitemapRenderOptions::MAX_SITEMAP_ITEMS) {
                throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
            }

            $sitemaps["sitemap_{$chunkIndex}.xml"] = $this->renderUrlSet(
                array_column($chunk, 'xml'),
                $stylesheetUrl,
            );
            // Index dates include page changes such as deletions, not just surviving URLs' dates.
            $lastModified = $unrepresentedEntryModifiedAt;

            foreach ($chunk as $item) {
                $lastModified = self::latest($lastModified, $item['entryModifiedAt']);
            }

            $indexEntries[] = ['url' => $options->chunkUrl($chunkIndex), 'lastModified' => $lastModified];
        }

        $index = $this->addStylesheet(
            $this->renderView('laravel-sitemap::sitemapindex', ['sitemaps' => $indexEntries]),
            $stylesheetUrl,
        );

        if (strlen($index) > $maxBytesPerSitemap) {
            throw new LogicException('The sitemap index exceeds the configured byte limit.');
        }

        $sitemaps['sitemap.xml'] = $index;

        return $sitemaps;
    }

    /**
     * @param  list<array{xml: string, entryModifiedAt: CarbonImmutable|null}>  $fragments
     * @return list<list<array{xml: string, entryModifiedAt: CarbonImmutable|null}>>
     */
    private function splitIntoChunks(array $fragments, int $maxTags, int $maxBytes, int $wrapperBytes): array
    {
        $chunks = [];
        $chunk = [];
        $chunkBytes = $wrapperBytes;

        foreach ($fragments as $fragment) {
            $fragmentBytes = strlen($fragment['xml']);

            if ($wrapperBytes + $fragmentBytes > $maxBytes) {
                throw new LogicException('A sitemap URL fragment exceeds the configured byte limit.');
            }

            if ($chunk !== [] && (count($chunk) >= $maxTags || $chunkBytes + $fragmentBytes > $maxBytes)) {
                $chunks[] = $chunk;
                $chunk = [];
                $chunkBytes = $wrapperBytes;
            }

            $chunk[] = $fragment;
            $chunkBytes += $fragmentBytes;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * @param  list<RenderedEntry>  $entries
     * @return array{
     *     fragments: list<array{xml: string, entryModifiedAt: CarbonImmutable|null}>,
     *     unrepresentedEntryModifiedAt: CarbonImmutable|null
     * }
     */
    private function uniqueUrlFragments(array $entries): array
    {
        $fragments = [];
        $seenUrls = [];
        $unrepresentedEntryModifiedAt = null;

        foreach ($entries as $entry) {
            $entryHasUniqueUrl = false;

            foreach ($entry->urls as $url) {
                if (isset($seenUrls[$url['url']])) {
                    continue;
                }

                $seenUrls[$url['url']] = true;
                $entryHasUniqueUrl = true;
                $fragments[] = ['xml' => $url['xml'], 'entryModifiedAt' => $entry->lastModifiedAt];
            }

            if (! $entryHasUniqueUrl) {
                $unrepresentedEntryModifiedAt = self::latest($unrepresentedEntryModifiedAt, $entry->lastModifiedAt);
            }
        }

        return [
            'fragments' => $fragments,
            'unrepresentedEntryModifiedAt' => $unrepresentedEntryModifiedAt,
        ];
    }

    private static function latest(?CarbonImmutable $first, ?CarbonImmutable $second): ?CarbonImmutable
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        return $first->max($second);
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
