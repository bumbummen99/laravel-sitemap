<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Listeners;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use Spatie\LaravelSettings\Events\SettingsLoaded;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\Settings;
use Spatie\LaravelSettings\SettingsEventSubscriber as BaseSubscriber;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

class SettingsEventSubscriber extends BaseSubscriber
{
    public function __construct(private SettingsCacheFactory $cacheFactory)
    {
        parent::__construct($cacheFactory);
    }

    public function subscribe(Dispatcher $dispatcher): void
    {
        $dispatcher->listen(SettingsSaved::class, function (SettingsSaved $event): void {
            if (! $event->settings instanceof TrackedSettings) {
                $this->cacheSettings($event->settings);
            }
        });

        $dispatcher->listen(SettingsLoaded::class, function (SettingsLoaded $event): void {
            if ($this->shouldCacheLoadedSettings($event)) {
                $this->cacheSettings($event->settings);
            }
        });
    }

    private function shouldCacheLoadedSettings(SettingsLoaded $event): bool
    {
        if ($event->loadedFromCache) {
            return false;
        }

        return ! $event->settings instanceof TrackedSettings
            || (DB::transactionLevel() === 0 && $event->settings->sitemapCacheRevision() !== null);
    }

    private function cacheSettings(Settings $settings): void
    {
        $cache = $this->cacheFactory->build($settings::repository());

        if ($cache->isEnabled()) {
            $cache->put($settings);
        }
    }
}
