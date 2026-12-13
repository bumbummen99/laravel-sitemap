<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Models\SitemapDeployment;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapEntries;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;

class GenerateSitemapCommand extends Command
{
    protected $signature = 'sitemap:generate
        {--deployment : Record this deployment and re-render only what it may have changed}
        {--entry=* : Re-render only the given entry classes}';

    protected $description = 'Rebuild every sitemap entry, the entries a deployment outdates, or the given entries.';

    public function handle(SitemapGenerator $generator, SitemapEntries $sitemapEntries): int
    {
        $configured = array_values(array_map(static fn (SitemapEntry $entry): string => $entry::class, $sitemapEntries->all()));
        $entries = [];

        foreach ((array) $this->option('entry') as $entry) {
            $index = array_search($entry, $configured, true);

            if ($index === false) {
                $this->error('The sitemap entry ['.(is_string($entry) ? $entry : '').'] is not configured.');

                return self::FAILURE;
            }

            $entries[] = $configured[$index];
        }

        if ($this->option('deployment')) {
            $release = config('laravel-sitemap.release');
            $release = is_scalar($release) && (string) $release !== '' ? (string) $release : null;

            if ($release !== null && SitemapDeployment::isSynchronized($release)) {
                $this->info("Release [{$release}] is already synchronized.");
            } else {
                SitemapDeployment::requestRebuild($release);
            }
        }

        SitemapChanges::requestEntryRebuild($entries);

        if (! $this->option('deployment') && $entries === []) {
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
