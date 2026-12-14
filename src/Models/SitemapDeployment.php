<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

class SitemapDeployment
{
    /**
     * Record the deployment date and durably request the rebuild a deployment needs.
     */
    public static function requestRebuild(): void
    {
        $connection = DB::connection();

        $connection->transaction(function () use ($connection): void {
            $connection->table('sitemap_deployment')->upsert(
                ['id' => 1, 'deployed_at' => now()->toDateTimeString()],
                ['id'],
                ['deployed_at'],
            );

            SitemapChanges::requestDeploymentRebuild();
        });
    }

    public static function lastDeployedAt(): ?Carbon
    {
        $date = DB::table('sitemap_deployment')->useWritePdo()->where('id', 1)->value('deployed_at');

        return $date === null ? null : Carbon::parse((string) $date);
    }
}
