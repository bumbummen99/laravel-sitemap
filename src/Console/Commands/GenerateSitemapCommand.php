<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

class GenerateSitemapCommand extends Command
{
    protected $signature = 'sitemap:generate';

    protected $description = 'Queue generation of the sitemap.';

    public function handle(): int
    {
        SitemapChanges::requestFullRebuild();
        $this->info('Sitemap generation queued.');

        return self::SUCCESS;
    }
}
