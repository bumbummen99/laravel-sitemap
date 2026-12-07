<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Settings;

use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Models\PageModification;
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

        if ($settings instanceof TrackedSettings && $settings->sitemapCacheRevision() === self::revision($settingsClass)) {
            return $settings;
        }

        $this->resetLoadedFromCache($settingsClass);

        return null;
    }

    /** @param class-string<Settings> $settingsClass */
    public static function revision(string $settingsClass): string
    {
        $pages = app(LaravelSitemap::class)->pagesForSettings($settingsClass);

        if ($pages === []) {
            throw new LogicException("No sitemap pages track settings {$settingsClass}.");
        }

        $versions = PageModification::query()->useWritePdo()->whereIn('page', $pages)->pluck('cache_version', 'page');

        return implode('|', array_map(fn (string $page): string => $page.':'.($versions[$page] ?? 0), $pages));
    }

    /** @param class-string<Settings> $settingsClass */
    private function resetLoadedFromCache(string $settingsClass): void
    {
        app(SettingsMapper::class)->initialize($settingsClass)->markLoadedFromCache(false);
    }
}
