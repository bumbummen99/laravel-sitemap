<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Support\ContentionTolerantLock;

/** @internal The configured cache store that holds sitemap publications and their locks. */
class SitemapCacheStore
{
    public const int LOCK_TTL_SECONDS = 120;

    private ?Repository $repository = null;

    public function repository(): Repository
    {
        return $this->repository ??= Cache::store(config('laravel-sitemap.cache_store'));
    }

    public function lock(string $key): Lock
    {
        $store = $this->repository()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        $lock = $store->lock($key, self::LOCK_TTL_SECONDS);

        return $lock instanceof CacheLock ? new ContentionTolerantLock($lock) : $lock;
    }
}
