<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;

class SetDeploymentTimestampCommand extends Command
{
    protected $signature = 'sitemap:set-deployment-timestamp';

    protected $description = 'Record the deployment timestamp used for sitemap entries.';

    public function handle(): int
    {
        $timestamp = now()->toIso8601String();

        if (! Cache::store(config('laravel-sitemap.cache_store'))->forever(DeploymentTimestamp::CACHE_KEY, $timestamp)) {
            throw new RuntimeException('Failed to store the sitemap deployment timestamp.');
        }

        $this->info("Sitemap deployment timestamp set to: {$timestamp}");

        return self::SUCCESS;
    }
}
