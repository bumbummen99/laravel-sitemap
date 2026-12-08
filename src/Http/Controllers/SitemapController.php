<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http\Controllers;

use Illuminate\Http\Response;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class SitemapController
{
    public function __construct(private SitemapSnapshotCache $snapshotCache) {}

    public function __invoke(): Response
    {
        return $this->serve('sitemap.xml');
    }

    public function chunk(string $index): Response
    {
        return $this->serve("sitemap_{$index}.xml");
    }

    private function serve(string $path): Response
    {
        $sitemaps = $this->snapshotCache->cached();

        if (! is_array($sitemaps)) {
            if ($path === 'sitemap.xml' && is_string($sitemaps)) {
                return response($sitemaps, Response::HTTP_OK, ['Content-Type' => 'application/xml']);
            }

            $sitemaps = $this->snapshotCache->restore();

            if ($sitemaps === null) {
                GenerateSitemap::dispatch()->afterCommit();

                return response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
                    ->header('Retry-After', '60');
            }

            if (SitemapRebuild::hasPendingRequest()) {
                GenerateSitemap::dispatch()->afterCommit();
            }
        }

        if (! isset($sitemaps[$path])) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        return response($sitemaps[$path], Response::HTTP_OK, ['Content-Type' => 'application/xml']);
    }
}
