<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http\Controllers;

use Illuminate\Http\Response;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class SitemapController
{
    public function __construct(private readonly SitemapSnapshotCache $snapshotCache) {}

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

        if ($sitemaps === null) {
            $sitemaps = $this->snapshotCache->restore();

            if ($sitemaps === null || SitemapRebuild::hasPendingRequest()) {
                GenerateSitemap::dispatch()->afterCommit();
            }
        }

        if ($sitemaps === null) {
            return response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Retry-After', '60');
        }

        if (! isset($sitemaps[$path])) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        return response($sitemaps[$path], Response::HTTP_OK, ['Content-Type' => 'application/xml']);
    }
}
