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
        $sitemap = Cache::store(config('laravel-sitemap.cache_store'))->get(GenerateSitemap::CACHE_KEY);

        if ($sitemap !== null) {
            return response($sitemap, Response::HTTP_OK, ['Content-Type' => 'application/xml']);
        }

        GenerateSitemap::dispatch()->afterCommit();

        return response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
            ->header('Retry-After', '60');
    }
}
