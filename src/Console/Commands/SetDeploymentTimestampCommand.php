<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;

class SetDeploymentTimestampCommand extends Command
{
    protected $signature = 'sitemap:set-deployment-timestamp';

    protected $description = 'Record the deployment timestamp used for sitemap entries.';

    public function handle(): int
    {
        $timestamp = DeploymentTimestamp::record()->toIso8601String();
        $this->info("Sitemap deployment timestamp set to: {$timestamp}");

        return self::SUCCESS;
    }
}
