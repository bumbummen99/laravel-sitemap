<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class SitemapSnapshotCache
{
    public const string CACHE_KEY = 'sitemap.xml';

    public const string LOCK_KEY = 'sitemap:generate';

    public const int LOCK_TTL_SECONDS = 120;

    private ?Repository $repository = null;

    public function __construct(private SitemapRenderer $renderer) {}

    /** @return array<string, string>|string|null A published set of files, a legacy XML document, or a miss. */
    public function cached(): array|string|null
    {
        $cached = $this->cache()->get(self::CACHE_KEY);

        if (is_string($cached)) {
            return $cached;
        }

        return is_array($cached) && isset($cached['sitemap.xml']) ? $cached : null;
    }

    public function hasCached(): bool
    {
        return $this->cached() !== null;
    }

    /** @param array<string, string> $sitemaps */
    public function publish(array $sitemaps): void
    {
        if (! $this->cache()->forever(self::CACHE_KEY, $sitemaps)) {
            throw new RuntimeException('Failed to cache the sitemap.');
        }
    }

    public function generationLock(): Lock
    {
        $store = $this->cache()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        return $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);
    }

    /** @return array<string, string>|null Published XML keyed by filename, or null before the first build. */
    public function restore(): ?array
    {
        $lock = $this->generationLock();

        if (! $lock->get()) {
            // Serve the committed snapshot without caching it over the active build's result.
            return $this->renderer->restoreSnapshot();
        }

        try {
            $cachedSitemaps = $this->cached();

            if (is_array($cachedSitemaps)) {
                return $cachedSitemaps;
            }

            $sitemaps = $this->renderer->restoreSnapshot();

            if ($sitemaps !== null) {
                $this->publish($sitemaps);
            }

            return $sitemaps;
        } finally {
            $lock->release();
        }
    }

    private function cache(): Repository
    {
        return $this->repository ??= Cache::store(config('laravel-sitemap.cache_store'));
    }
}
