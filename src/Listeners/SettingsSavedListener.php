<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Listeners;

use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use Spatie\LaravelSettings\Events\SettingsSaved;

class SettingsSavedListener
{
    public function __construct(private readonly LaravelSitemap $sitemap) {}

    public function handle(SettingsSaved $event): void
    {
        if ($event->settings instanceof TrackedSettings) {
            SitemapChanges::record($this->sitemap->pagesForSettings($event->settings::class));
        }
    }
}
