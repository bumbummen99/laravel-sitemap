<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Listeners;

use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Support\TrackedSettingsRevision;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

class SettingsSavedListener
{
    public function __construct(
        private readonly LaravelSitemap $sitemap,
        private readonly SettingsCacheFactory $cacheFactory,
    ) {}

    public function handle(SettingsSaved $event): void
    {
        $pages = $this->sitemap->pagesForSettings($event->settings::class);

        if ($pages === []) {
            return;
        }

        SitemapChanges::record($pages);
        $this->cacheTrackedSettingsAfterCommit($event);
    }

    private function cacheTrackedSettingsAfterCommit(SettingsSaved $event): void
    {
        if (DB::transactionLevel() === 0 || ! $event->settings instanceof TrackedSettings) {
            return;
        }

        $cache = $this->cacheFactory->build($event->settings::repository());

        if (! $cache->isEnabled()) {
            return;
        }

        // Keep the saved values and their revision together until the transaction commits.
        $settings = clone $event->settings;
        $settings->setSitemapCacheRevision(TrackedSettingsRevision::for($settings::class));
        DB::afterCommit(static fn () => $cache->put($settings));
    }
}
