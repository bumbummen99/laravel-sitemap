<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use Spatie\LaravelSettings\Exceptions\CouldNotUnserializeSettings;
use Spatie\LaravelSettings\Settings;
use Spatie\LaravelSettings\SettingsCache;
use Spatie\LaravelSettings\SettingsMapper;

class RevisionedSettingsCache extends SettingsCache
{
    /** @param class-string<Settings> $settingsClass */
    public function get(string $settingsClass): ?Settings
    {
        if (! $this->isEnabled() || ! is_a($settingsClass, TrackedSettings::class, true)) {
            return parent::get($settingsClass);
        }

        if (DB::transactionLevel() > 0) {
            $this->resetLoadedFromCache($settingsClass);

            return null;
        }

        $settings = parent::get($settingsClass);

        if ($settings !== null && ! $settings instanceof $settingsClass) {
            throw new CouldNotUnserializeSettings;
        }

        if ($settings instanceof TrackedSettings && $settings->sitemapCacheRevision() === TrackedSettingsRevision::for($settingsClass)) {
            return $settings;
        }

        $this->resetLoadedFromCache($settingsClass);

        return null;
    }

    public function put(Settings $settings): void
    {
        // Tracked saves invalidate by revision; only reads outside a transaction can fill the cache.
        if ($settings instanceof TrackedSettings && (DB::transactionLevel() > 0 || $settings->sitemapCacheRevision() === null)) {
            return;
        }

        parent::put($settings);
    }

    /** @param class-string<Settings> $settingsClass */
    private function resetLoadedFromCache(string $settingsClass): void
    {
        app(SettingsMapper::class)->initialize($settingsClass)->markLoadedFromCache(false);
    }
}
