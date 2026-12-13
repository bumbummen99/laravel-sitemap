<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

class SitemapDeployment
{
    /**
     * Record the deployment date and release, and request the rebuild a deployment needs. The request
     * is durable, so a failed build retries it even though the release counts as synchronized.
     */
    public static function requestRebuild(?string $release = null): void
    {
        $connection = DB::connection();

        $connection->transaction(function () use ($connection, $release): void {
            $connection->table('sitemap_deployment')->upsert(
                ['id' => 1, 'deployed_at' => now()->toDateTimeString(), 'release' => $release === null ? null : hash('sha256', $release)],
                ['id'],
                ['deployed_at', 'release'],
            );

            SitemapChanges::requestDeploymentRebuild();
        });
    }

    public static function isSynchronized(string $release): bool
    {
        return DB::table('sitemap_deployment')->useWritePdo()->where('id', 1)->value('release') === hash('sha256', $release);
    }

    public static function lastDeployedAt(): ?Carbon
    {
        $date = DB::table('sitemap_deployment')->useWritePdo()->where('id', 1)->value('deployed_at');

        return $date === null ? null : Carbon::parse((string) $date);
    }
}
