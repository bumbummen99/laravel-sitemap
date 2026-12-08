<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;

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
        $sitemaps = Cache::store(config('laravel-sitemap.cache_store'))->get(GenerateSitemap::CACHE_KEY);

        if ($sitemaps === null || (is_array($sitemaps) && ! isset($sitemaps['sitemap.xml']))) {
            GenerateSitemap::dispatch()->afterCommit();

            return response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Retry-After', '60');
        }

        $sitemap = is_array($sitemaps)
            ? ($sitemaps[$path] ?? null)
            : ($path === 'sitemap.xml' && is_string($sitemaps) ? $sitemaps : null);

        if ($sitemap === null) {
            return response('', Response::HTTP_NOT_FOUND);
        }

        return response($sitemap, Response::HTTP_OK, ['Content-Type' => 'application/xml']);
    }
}
