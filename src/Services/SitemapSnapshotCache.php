<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SitemapSnapshotCache
{
    public const string CACHE_KEY = 'sitemap.xml';

    public const string LOCK_KEY = 'sitemap:generate';

    public const int LOCK_TTL_SECONDS = 120;

    private ?Repository $repository = null;

    public function __construct(private readonly SitemapSnapshotStore $snapshots) {}

    /** @return array<string, string>|null XML files keyed by filename, or a cache miss. */
    public function cached(): ?array
    {
        $cached = $this->cache()->get(self::CACHE_KEY);

        if ($cached === null) {
            return null;
        }

        if (is_string($cached)) {
            return ['sitemap.xml' => $cached];
        }

        if ($this->isFileMap($cached)) {
            return $cached;
        }

        Log::warning('Ignoring an invalid cached sitemap publication.');

        return null;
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
        $canPublish = $lock->get();

        try {
            $cachedSitemaps = $this->cached();

            if ($cachedSitemaps !== null) {
                return $cachedSitemaps;
            }

            $sitemaps = $this->snapshots->restorePublishedFiles();

            // With an active build, serve the snapshot without replacing the cache.
            if ($canPublish && $sitemaps !== null) {
                $this->warm($sitemaps);
            }

            return $sitemaps;
        } finally {
            if ($canPublish) {
                $lock->release();
            }
        }
    }

    /**
     * Warming is only an optimization: the stored snapshot is served even if the cache rejects it.
     *
     * @param  array<string, string>  $sitemaps
     */
    private function warm(array $sitemaps): void
    {
        try {
            $this->publish($sitemaps);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @phpstan-assert-if-true array<string, string> $value */
    private function isFileMap(mixed $value): bool
    {
        if (! is_array($value) || ! isset($value['sitemap.xml'])) {
            return false;
        }

        foreach ($value as $filename => $xml) {
            if (! is_string($filename) || ! is_string($xml)) {
                return false;
            }
        }

        return true;
    }

    private function cache(): Repository
    {
        return $this->repository ??= Cache::store(config('laravel-sitemap.cache_store'));
    }
}
