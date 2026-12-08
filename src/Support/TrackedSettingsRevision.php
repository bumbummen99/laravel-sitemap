<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use LogicException;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use Spatie\LaravelSettings\Settings;

class TrackedSettingsRevision
{
    /** @param class-string<Settings> $settingsClass */
    public static function for(string $settingsClass): string
    {
        $pages = app(LaravelSitemap::class)->pagesForSettings($settingsClass);

        if ($pages === []) {
            throw new LogicException("No sitemap pages track settings {$settingsClass}.");
        }

        $versions = PageModification::query()
            ->useWritePdo()
            ->whereIn('page', $pages)
            ->pluck('cache_version', 'page');

        return implode('|', array_map(
            fn (string $page): string => $page.':'.($versions[$page] ?? 0),
            $pages,
        ));
    }
}
