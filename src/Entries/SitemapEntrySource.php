<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapEntryChanges;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSitemapEntry;
use Spatie\Sitemap\Tags\Url;

abstract class SitemapEntrySource implements TrackedSitemapEntry
{
    use TracksSitemapEntryChanges;

    public ?float $priority = null;

    public ?string $changeFrequency = Url::CHANGE_FREQUENCY_MONTHLY;

    protected function createUrl(
        string $location,
        CarbonInterface $lastModificationDate,
        ?Model $model = null,
    ): Url {
        return $this->configureUrl(Url::create($location), $lastModificationDate, $model);
    }

    protected function configureUrl(Url $url, CarbonInterface $lastModificationDate, ?Model $model = null): Url
    {
        $url->setLastModificationDate($lastModificationDate);

        if ($url->changeFrequency === null && $this->changeFrequency !== null) {
            $url->setChangeFrequency($this->changeFrequency);
        }

        if ($url->priority === null && $this->priority !== null) {
            $url->setPriority($this->priority);
        }

        // Customizers can replace the tag, but the entry still owns its lastmod.
        return $this->customizeUrl($url, $model)->setLastModificationDate($lastModificationDate);
    }

    protected function customizeUrl(Url $url, ?Model $model): Url
    {
        return $url;
    }
}
