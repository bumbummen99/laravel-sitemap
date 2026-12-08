<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

class GenerateSitemapCommand extends Command
{
    /**
     * The command signature.
     */
    protected $signature = 'sitemap:generate';

    /**
     * The command description.
     */
    protected $description = 'Queue generation of the sitemap.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        SitemapChanges::record([]);
        $this->info('Sitemap generation queued.');

        return self::SUCCESS;
    }
}
