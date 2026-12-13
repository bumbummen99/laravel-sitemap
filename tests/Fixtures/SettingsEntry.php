<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\ChangeStrategies\SettingsChanges;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapEntryChanges;
use SkyRaptor\LaravelSitemap\Contracts\HasChangeStrategies;
use Spatie\Sitemap\Tags\Url;

class SettingsEntry implements HasChangeStrategies
{
    use TracksSitemapEntryChanges;

    public function modificationPage(): ?string
    {
        return 'settings-page';
    }

    public function changeStrategies(): array
    {
        return [new SettingsChanges([FixtureSettings::class])];
    }

    /** @return iterable<Url> */
    public function urls(): iterable
    {
        $url = Url::create('https://example.test/settings');
        $lastModified = $this->getLastModificationDate();

        yield $lastModified === null ? $url : $url->setLastModificationDate($lastModified);
    }
}
