<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;

class SitemapController
{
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
        $cache = Cache::store(config('laravel-sitemap.cache_store'));
        $sitemaps = $cache->get(GenerateSitemap::CACHE_KEY);

        if (! is_array($sitemaps) || ! isset($sitemaps['sitemap.xml'])) {
            if ($path === 'sitemap.xml' && is_string($sitemaps)) {
                return response($sitemaps, Response::HTTP_OK, ['Content-Type' => 'application/xml']);
            }

            $sitemaps = app(SitemapRenderer::class)->restoreSnapshot();

            if ($sitemaps === null) {
                GenerateSitemap::dispatch()->afterCommit();

                return response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
                    ->header('Retry-After', '60');
            }

            if (! $cache->forever(GenerateSitemap::CACHE_KEY, $sitemaps)) {
                throw new RuntimeException('Failed to restore the sitemap cache.');
            }

            if (SitemapRebuild::query()->useWritePdo()
                ->whereColumn('requested_version', '>', 'completed_version')->exists()) {
                GenerateSitemap::dispatch()->afterCommit();
            }
        }

        if (! isset($sitemaps[$path])) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        return response($sitemaps[$path], Response::HTTP_OK, ['Content-Type' => 'application/xml']);
    }
}
