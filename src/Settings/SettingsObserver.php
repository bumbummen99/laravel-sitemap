<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Settings;

use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\LaravelSitemap;
use SkyRaptor\LaravelSitemap\SitemapChanges;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

class SettingsObserver
{
    public function saved(SettingsSaved $event): void
    {
        $pages = app(LaravelSitemap::class)->pagesForSettings($event->settings::class);

        if ($pages === []) {
            return;
        }

        SitemapChanges::record($pages);

        if (DB::transactionLevel() > 0 && $event->settings instanceof TrackedSettings) {
            $cache = app(SettingsCacheFactory::class)->build($event->settings::repository());

            if ($cache->isEnabled()) {
                $settings = clone $event->settings;
                $settings->setSitemapCacheRevision(RevisionedSettingsCache::revision($settings::class));
                DB::afterCommit(static fn () => $cache->put($settings));
            }
        }
    }
}
