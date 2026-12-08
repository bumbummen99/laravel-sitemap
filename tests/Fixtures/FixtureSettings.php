<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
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
