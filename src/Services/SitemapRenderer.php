<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonInterface;
use LogicException;
use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\SitemapIndex;
use Spatie\Sitemap\Tags\Sitemap as SitemapTag;
use Spatie\Sitemap\Tags\Url;

class SitemapRenderer
{
    public function __construct(private LaravelSitemap $laravelSitemap) {}

    /** @return array<string, string> */
    public function render(): array
    {
        $deployment = DeploymentTimestamp::get();
        $maxTagsPerSitemap = config('laravel-sitemap.max_tags_per_sitemap', 50000);

        if (! is_int($maxTagsPerSitemap) || $maxTagsPerSitemap < 1 || $maxTagsPerSitemap > 50000) {
            throw new LogicException('The maximum number of URLs per sitemap must be between 1 and 50000.');
        }

        $stylesheetUrl = config('laravel-sitemap.stylesheet_url');

        if ($stylesheetUrl !== null && ! is_string($stylesheetUrl)) {
            throw new LogicException('The sitemap stylesheet URL must be a string or null.');
        }

        /** @var list<array{url: Url, lastModified: CarbonInterface}> $urls */
        $urls = [];
        /** @var array<string, true> $seenUrls */
        $seenUrls = [];
        /** @var array<string, string> $sitemaps */
        $sitemaps = [];
        /** @var SitemapIndex|null $sitemapIndex */
        $sitemapIndex = null;
        $chunkIndex = 0;

        foreach ($this->laravelSitemap->entries() as $entry) {
            $entryLastModified = $entry->getLastModificationDate($deployment);

            foreach ($entry->urls($deployment) as $url) {
                if (isset($seenUrls[$url->url])) {
                    continue;
                }

                $seenUrls[$url->url] = true;
                $urls[] = ['url' => $url, 'lastModified' => $entryLastModified];

                if ($sitemapIndex === null && count($urls) > $maxTagsPerSitemap) {
                    $sitemapIndex = SitemapIndex::create();
                    $firstChunk = array_splice($urls, 0, $maxTagsPerSitemap);
                    $this->addSitemapChunk($firstChunk, $chunkIndex++, $sitemaps, $sitemapIndex, $stylesheetUrl);
                }

                if ($sitemapIndex !== null && count($urls) === $maxTagsPerSitemap) {
                    $this->addSitemapChunk($urls, $chunkIndex++, $sitemaps, $sitemapIndex, $stylesheetUrl);
                    $urls = [];
                }
            }
        }

        if ($sitemapIndex === null) {
            return ['sitemap.xml' => $this->renderUrls($urls, $stylesheetUrl)];
        }

        if ($urls !== []) {
            $this->addSitemapChunk($urls, $chunkIndex, $sitemaps, $sitemapIndex, $stylesheetUrl);
        }

        $sitemaps['sitemap.xml'] = $this->addStylesheet($sitemapIndex->render(), $stylesheetUrl);

        return $sitemaps;
    }

    /** @param list<array{url: Url, lastModified: CarbonInterface}> $urls */
    private function renderUrls(array $urls, ?string $stylesheetUrl): string
    {
        $sitemap = Sitemap::create();

        foreach ($urls as $item) {
            $sitemap->add($item['url']);
        }

        return $this->addStylesheet($sitemap->render(), $stylesheetUrl);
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

    /**
     * @param  list<array{url: Url, lastModified: CarbonInterface}>  $urls
     * @param  array<string, string>  $sitemaps
     */
    private function addSitemapChunk(
        array $urls,
        int $chunkIndex,
        array &$sitemaps,
        SitemapIndex $sitemapIndex,
        ?string $stylesheetUrl,
    ): void {
        if ($chunkIndex >= 50000) {
            throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
        }

        $path = "sitemap_{$chunkIndex}.xml";
        $sitemaps[$path] = $this->renderUrls($urls, $stylesheetUrl);
        $lastModified = null;

        foreach ($urls as $item) {
            $lastModified = $lastModified === null
                ? $item['lastModified']
                : $lastModified->max($item['lastModified']);
        }

        $sitemapTag = SitemapTag::create(route('sitemap.chunk', ['index' => $chunkIndex]))
            ->setLastModificationDate($lastModified ?? DeploymentTimestamp::get());

        $sitemapIndex->add($sitemapTag);
    }
}
