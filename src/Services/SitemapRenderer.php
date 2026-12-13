<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonInterface;
use LogicException;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Contracts\DeploymentStrategy;
use SkyRaptor\LaravelSitemap\Contracts\GroupedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\KeyedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use Spatie\Sitemap\Tags\Url;

/**
 * @phpstan-type RenderedUrl array{item_key: string, url_hash: string, xml: string, xml_hash: string, bytes: int, file_group: string}
 */
class SitemapRenderer
{
    private const string FRAGMENT_MARKER = '<!-- sitemap URL fragments -->';

    public function __construct(private readonly SitemapEntries $entries) {}

    /**
     * Render the URL fragments of each of the entry's models by key, each URL once per model.
     * Without keys, render every model after the given key up to the until key, in key order; an entry that does not
     * list models renders as one item. Consume each item's URLs before the next item.
     *
     * @param  list<string>|null  $keys
     * @return iterable<string, iterable<RenderedUrl>>
     */
    public function renderItems(SitemapEntry $entry, ?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
    {
        $deployedAt = $this->deployedAt($entry);
        $items = $entry instanceof KeyedSitemapEntry ? $entry->urlsByItem($keys, $afterKey, $untilKey) : ['' => $entry->urls()];

        foreach ($items as $key => $urls) {
            yield (string) $key => $this->renderUrls($entry, self::itemKey((string) $key), $urls, $deployedAt);
        }
    }

    /** The latest change its deployment strategies report, which every URL of the entry reflects. */
    private function deployedAt(SitemapEntry $entry): ?CarbonInterface
    {
        $latest = null;

        foreach ($this->entries->strategiesOf($entry, DeploymentStrategy::class) as $strategy) {
            $modifiedAt = $strategy->lastModifiedAt($entry::class);

            if ($modifiedAt !== null && ($latest === null || $modifiedAt->greaterThan($latest))) {
                $latest = $modifiedAt;
            }
        }

        return $latest;
    }

    /**
     * @param  iterable<Url>  $urls
     * @return iterable<RenderedUrl>
     */
    private function renderUrls(SitemapEntry $entry, string $itemKey, iterable $urls, ?CarbonInterface $deployedAt): iterable
    {
        $rendered = [];

        foreach ($urls as $tag) {
            // Asked before the tag may be cloned below, so entries can look up the tag they created.
            $group = SitemapGroup::parse($entry instanceof GroupedSitemapEntry ? $entry->sitemapGroup($tag) : null, $entry::class);

            if ($deployedAt !== null && ($tag->lastModificationDate === null || $deployedAt->greaterThan($tag->lastModificationDate))) {
                $tag = (clone $tag)->setLastModificationDate($deployedAt);
            }

            $urlHash = hash('xxh128', $tag->url);

            if (isset($rendered[$urlHash])) {
                continue;
            }

            $rendered[$urlHash] = true;
            $xml = trim($this->renderView('sitemap::'.$tag->getType(), ['tag' => $tag]));

            if (! str_starts_with($xml, '<url>') || ! str_ends_with($xml, '</url>')) {
                throw new RuntimeException('Expected a sitemap URL fragment for '.$entry::class.'.');
            }

            $xml = '    '.$xml."\n";

            yield ['item_key' => $itemKey, 'url_hash' => $urlHash, 'xml' => $xml, 'xml_hash' => hash('xxh128', $xml), 'bytes' => strlen($xml), 'file_group' => $group];
        }
    }

    /** Keys too long to store are hashed; changes to such models re-render their entry as a whole. */
    private static function itemKey(string $key): string
    {
        return strlen($key) <= SitemapChanges::MAX_KEY_LENGTH ? $key : 'xxh128:'.hash('xxh128', $key);
    }

    /** The bytes of the URL set around the fragments of a child sitemap. */
    public function urlSetBytes(SitemapRenderOptions $options): int
    {
        [$header, $footer] = $this->urlSet($options);

        return strlen($header) + strlen($footer);
    }

    /** @param iterable<string> $fragments */
    public function assembleUrlSet(iterable $fragments, SitemapRenderOptions $options): TemporarySitemapStream
    {
        [$header, $footer] = $this->urlSet($options);
        $sitemap = new TemporarySitemapStream;
        $sitemap->append($header);

        foreach ($fragments as $fragment) {
            $sitemap->append($fragment);
        }

        $sitemap->append($footer);
        $sitemap->seal();

        return $sitemap;
    }

    /** @param list<array{url: string, lastModified: CarbonInterface}> $sitemaps The URL and modification time of each child sitemap. */
    public function assembleIndex(array $sitemaps, SitemapRenderOptions $options): TemporarySitemapStream
    {
        if (count($sitemaps) > SitemapRenderOptions::MAX_SITEMAP_ITEMS) {
            throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
        }

        $index = $this->addStylesheet(
            $this->renderView('laravel-sitemap::sitemapindex', ['sitemaps' => $sitemaps]),
            $options->stylesheetUrl,
        );

        if (strlen($index) > $options->maxBytesPerSitemap) {
            throw new LogicException('The sitemap index exceeds the configured byte limit.');
        }

        $stream = new TemporarySitemapStream;
        $stream->append($index);
        $stream->seal();

        return $stream;
    }

    /** @return array{string, string} The header and footer around the URL fragments. */
    private function urlSet(SitemapRenderOptions $options): array
    {
        $wrapper = $this->addStylesheet(
            $this->renderView('laravel-sitemap::urlset', ['fragments' => [self::FRAGMENT_MARKER]]),
            $options->stylesheetUrl,
        );
        $parts = explode(self::FRAGMENT_MARKER, $wrapper);

        if (count($parts) !== 2) {
            throw new RuntimeException('The sitemap URL set must render its fragments exactly once.');
        }

        if (strlen($wrapper) - strlen(self::FRAGMENT_MARKER) > $options->maxBytesPerSitemap) {
            throw new LogicException('The sitemap XML wrapper exceeds the configured byte limit.');
        }

        return [$parts[0], $parts[1]];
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
