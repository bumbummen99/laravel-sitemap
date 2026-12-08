<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** The time of the last deployment, used as lastmod for content without its own modification date. */
class DeploymentTimestamp
{
    private const string CACHE_KEY = 'sitemap:deployment_timestamp';

    /** Return the recorded timestamp, recording the current time if none exists yet. */
    public static function get(): CarbonImmutable
    {
        $cache = self::cache();
        $cache->add(self::CACHE_KEY, CarbonImmutable::now()->toIso8601String());
        $timestamp = $cache->get(self::CACHE_KEY);

        if (! is_string($timestamp)) {
            throw new RuntimeException('The sitemap deployment timestamp could not be read.');
        }

        return CarbonImmutable::parse($timestamp);
    }

    public static function record(): CarbonImmutable
    {
        $timestamp = CarbonImmutable::now();

        if (! self::cache()->forever(self::CACHE_KEY, $timestamp->toIso8601String())) {
            throw new RuntimeException('Failed to store the sitemap deployment timestamp.');
        }

        return $timestamp;
    }

    private static function cache(): Repository
    {
        return Cache::store(config('laravel-sitemap.cache_store'));
    }
}
