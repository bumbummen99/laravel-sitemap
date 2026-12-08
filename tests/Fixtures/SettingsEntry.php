<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Carbon\CarbonInterface;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapEntryChanges;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSitemapEntry;
use Spatie\Sitemap\Tags\Url;

class SettingsEntry implements TrackedSitemapEntry
{
    use TracksSitemapEntryChanges;

    public function modificationPage(): ?string
    {
        return 'settings-page';
    }

    /** @return list<class-string<FixtureSettings>> */
    public function trackedSettings(): array
    {
        return [FixtureSettings::class];
    }

    /** @return iterable<Url> */
    public function urls(CarbonInterface $lastDeployment): iterable
    {
        yield Url::create('https://example.test/settings')
            ->setLastModificationDate($this->getLastModificationDate($lastDeployment));
    }
}
