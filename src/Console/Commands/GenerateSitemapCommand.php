<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Models\SitemapDeployment;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;

class GenerateSitemapCommand extends Command
{
    protected $signature = 'sitemap:generate {--deployment : Record this deployment as a lastmod baseline}';

    protected $description = 'Rebuild every sitemap entry.';

    public function handle(SitemapGenerator $generator): int
    {
        if ($this->option('deployment')) {
            SitemapDeployment::requestRebuild();
        } else {
            SitemapChanges::requestFullRebuild();
        }

        if (GenerationMode::fromConfiguration() === GenerationMode::Queue) {
            $this->info('Sitemap generation queued.');

            return self::SUCCESS;
        }

        try {
            if ($generator->generate() === null) {
                $this->info('The sitemap is up to date.');
            } else {
                $this->info('Sitemap generated.');
            }
        } catch (LockTimeoutException) {
            $this->info('Another process is building the sitemap; the rebuild runs after it.');
        }

        return self::SUCCESS;
    }
}
