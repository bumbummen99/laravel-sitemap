<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The time of the last deployment, used as lastmod for content without its own modification date.
 * It is stored in the database so that losing the cache cannot move published dates.
 */
class DeploymentTimestamp
{
    private const int ID = 1;

    /** Return the recorded timestamp, recording the current time if none exists yet. */
    public static function get(): CarbonImmutable
    {
        self::query()->insertOrIgnore(['id' => self::ID, 'deployed_at' => CarbonImmutable::now()->toIso8601String()]);
        $timestamp = self::query()->useWritePdo()->where('id', self::ID)->value('deployed_at');

        if (! is_string($timestamp)) {
            throw new RuntimeException('The sitemap deployment timestamp could not be read.');
        }

        return CarbonImmutable::parse($timestamp);
    }

    public static function record(): CarbonImmutable
    {
        $timestamp = CarbonImmutable::now();
        self::query()->upsert(['id' => self::ID, 'deployed_at' => $timestamp->toIso8601String()], ['id'], ['deployed_at']);

        return $timestamp;
    }

    private static function query(): Builder
    {
        return DB::table('sitemap_deployments');
    }
}
