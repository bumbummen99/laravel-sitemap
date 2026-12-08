<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;

class SitemapSnapshotCache
{
    /** @return array<string, string>|null Published XML keyed by filename, or null before the first build. */
    public function restore(): ?array
    {
        $cache = Cache::store(config('laravel-sitemap.cache_store'));
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        $lock = $store->lock(GenerateSitemap::LOCK_KEY, GenerateSitemap::LOCK_TTL_SECONDS);

        if (! $lock->get()) {
            // Serve the committed snapshot without caching it over the active build's result.
            return app(SitemapRenderer::class)->restoreSnapshot();
        }

        try {
            $cachedSitemaps = $cache->get(GenerateSitemap::CACHE_KEY);

            if (is_array($cachedSitemaps) && isset($cachedSitemaps['sitemap.xml'])) {
                return $cachedSitemaps;
            }

            $sitemaps = app(SitemapRenderer::class)->restoreSnapshot();

            if ($sitemaps !== null && ! $cache->forever(GenerateSitemap::CACHE_KEY, $sitemaps)) {
                throw new RuntimeException('Failed to restore the sitemap cache.');
            }

            return $sitemaps;
        } finally {
            $lock->release();
        }
    }
}
