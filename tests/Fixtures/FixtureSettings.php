<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\Settings\TrackedSettings;
use SkyRaptor\LaravelSitemap\Settings\TracksSitemapSettings;
use Spatie\LaravelSettings\Settings;

class FixtureSettings extends Settings implements TrackedSettings
{
    use TracksSitemapSettings;

    public string $title;

    public static function group(): string
    {
        return 'fixture';
    }
}
