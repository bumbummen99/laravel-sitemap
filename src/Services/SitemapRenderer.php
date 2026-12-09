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

        return RenderedEntry::fromFragments($lastModifiedAt, $this->renderFragments($entry));
    }

    /** @return iterable<string, string> */
    private function renderFragments(SitemapEntry $entry): iterable
    {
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

            yield $url => '    '.$xml."\n";
        }
    }

    /**
     * Assemble XML files in entry order, keeping the first occurrence of each URL.
     *
     * @param  list<RenderedEntry>  $entries
     */
    public function assemble(array $entries, SitemapRenderOptions $options): SitemapFiles
    {
        $maxTagsPerSitemap = $options->maxTagsPerSitemap;
        $maxBytesPerSitemap = $options->maxBytesPerSitemap;
        $stylesheetUrl = $options->stylesheetUrl;
        $marker = '<!-- sitemap URL fragments -->';
        $wrapper = $this->addStylesheet(
            $this->renderView('laravel-sitemap::urlset', ['fragments' => [$marker]]),
            $stylesheetUrl,
        );
        $parts = explode($marker, $wrapper);

        if (count($parts) !== 2) {
            throw new RuntimeException('The sitemap URL set must render its fragments exactly once.');
        }

        [$header, $footer] = $parts;
        $wrapperBytes = strlen($header) + strlen($footer);

        if ($wrapperBytes > $maxBytesPerSitemap) {
            throw new LogicException('The sitemap XML wrapper exceeds the configured byte limit.');
        }

        $sitemaps = new SitemapFiles;
        $chunkDates = [];
        $chunk = new TemporarySitemapStream;
        $chunk->append($header);
        $chunkTags = 0;
        $chunkBytes = $wrapperBytes;
        $chunkDate = null;
        $seenUrls = [];
        $unrepresentedEntryModifiedAt = null;

        foreach ($entries as $entry) {
            $entryHasUniqueUrl = false;

            foreach ($entry->fragments() as $url => $fragment) {
                if (isset($seenUrls[$url])) {
                    continue;
                }

                $seenUrls[$url] = true;
                $entryHasUniqueUrl = true;
                $bytes = strlen($fragment);

                if ($wrapperBytes + $bytes > $maxBytesPerSitemap) {
                    throw new LogicException('A sitemap URL fragment exceeds the configured byte limit.');
                }

                if ($chunkTags >= $maxTagsPerSitemap || $chunkBytes + $bytes > $maxBytesPerSitemap) {
                    $index = count($chunkDates);

                    if ($index >= SitemapRenderOptions::MAX_SITEMAP_ITEMS - 1) {
                        throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
                    }

                    $chunk->append($footer);
                    $sitemaps->add("sitemap_{$index}.xml", $chunk);
                    $chunkDates[] = $chunkDate;
                    $chunk = new TemporarySitemapStream;
                    $chunk->append($header);
                    $chunkTags = 0;
                    $chunkBytes = $wrapperBytes;
                    $chunkDate = null;
                }

                $chunk->append($fragment);
                $chunkTags++;
                $chunkBytes += $bytes;
                $chunkDate = self::latest($chunkDate, $entry->lastModifiedAt);
            }

            if (! $entryHasUniqueUrl) {
                $unrepresentedEntryModifiedAt = self::latest($unrepresentedEntryModifiedAt, $entry->lastModifiedAt);
            }
        }

        unset($seenUrls);
        $chunk->append($footer);

        if ($chunkDates === []) {
            $sitemaps->add('sitemap.xml', $chunk);

            return $sitemaps;
        }

        $sitemaps->add('sitemap_'.count($chunkDates).'.xml', $chunk);
        $chunkDates[] = $chunkDate;
        $indexEntries = [];

        foreach ($chunkDates as $index => $date) {
            $indexEntries[] = [
                'url' => $options->chunkUrl($index),
                'lastModified' => self::latest($unrepresentedEntryModifiedAt, $date),
            ];
        }

        $index = $this->addStylesheet(
            $this->renderView('laravel-sitemap::sitemapindex', ['sitemaps' => $indexEntries]),
            $stylesheetUrl,
        );

        if (strlen($index) > $maxBytesPerSitemap) {
            throw new LogicException('The sitemap index exceeds the configured byte limit.');
        }

        $indexStream = new TemporarySitemapStream;
        $indexStream->append($index);
        $sitemaps->add('sitemap.xml', $indexStream);

        return $sitemaps;
    }

    private static function latest(?CarbonImmutable $first, ?CarbonImmutable $second): ?CarbonImmutable
    {
        if ($first === null || $second === null) {
            return $first ?? $second;
        }

        return $first->max($second);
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
