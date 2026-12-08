<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class SettingsEntry extends SitemapEntry
{
    public const ?string MODIFICATION_PAGE = 'settings-page';

    public const array TRACKED_SETTINGS = [FixtureSettings::class];

    public function getUrl(): string
    {
        return 'https://example.test/settings';
    }
}
