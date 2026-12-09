<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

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

        return $store->lock($key, self::LOCK_TTL_SECONDS);
    }
}
