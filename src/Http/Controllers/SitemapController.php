<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http\Controllers;

use Illuminate\Http\Response;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class SitemapController
{
    public function __construct(
        private readonly SitemapSnapshotCache $snapshotCache,
        private readonly SitemapGenerator $generator,
    ) {}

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
        $sitemaps = GenerationMode::fromConfiguration() === GenerationMode::Request
            ? $this->generator->generateIfStale()
            : $this->publishedOrQueued();

        if ($sitemaps === null) {
            return response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Retry-After', '60');
        }

        if (! isset($sitemaps[$path])) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        return response($sitemaps[$path], Response::HTTP_OK, ['Content-Type' => 'application/xml']);
    }

    /**
     * Serve the published sitemap; warm reads need no database. On a cache miss, also queue
     * a rebuild if there is no sitemap yet or pending work.
     *
     * @return array<string, string>|null
     */
    private function publishedOrQueued(): ?array
    {
        $sitemaps = $this->snapshotCache->cached();

        if ($sitemaps !== null) {
            return $sitemaps;
        }

        $sitemaps = $this->snapshotCache->restore();

        if ($sitemaps === null || SitemapRebuild::hasPendingRequest()) {
            GenerateSitemap::dispatch()->afterCommit();
        }

        return $sitemaps;
    }
}
