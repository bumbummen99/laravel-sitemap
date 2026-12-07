<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Settings;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Events\SettingsLoaded;
use Spatie\LaravelSettings\Events\SettingsSaved;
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
            if ($event->settings instanceof TrackedSettings) {
                return;
            }

            $cache = $this->cacheFactory->build($event->settings::repository());

            if ($cache->isEnabled()) {
                $cache->put($event->settings);
            }
        });

        $dispatcher->listen(SettingsLoaded::class, function (SettingsLoaded $event): void {
            if ($event->loadedFromCache || ($event->settings instanceof TrackedSettings
                && (DB::transactionLevel() > 0 || $event->settings->sitemapCacheRevision() === null))) {
                return;
            }

            $cache = $this->cacheFactory->build($event->settings::repository());

            if ($cache->isEnabled()) {
                $cache->put($event->settings);
            }
        });
    }
}
