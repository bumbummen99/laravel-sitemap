<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class DeploymentTimestamp
{
    public const string CACHE_KEY = 'sitemap:deployment_timestamp';

    public static function get(): CarbonImmutable
    {
        $cache = Cache::store(config('laravel-sitemap.cache_store'));
        $timestamp = $cache->get(self::CACHE_KEY);

        if ($timestamp === null) {
            $cache->add(self::CACHE_KEY, Carbon::now()->toIso8601String());
            $timestamp = $cache->get(self::CACHE_KEY);
        }

        if (! is_string($timestamp)) {
            throw new RuntimeException('The sitemap deployment timestamp could not be read.');
        }

        return CarbonImmutable::parse($timestamp);
    }
}
