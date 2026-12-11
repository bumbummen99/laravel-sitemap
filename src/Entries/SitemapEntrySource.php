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

    /** @param list<int|string> $ids */
    public function usesAnyMedia(array $ids): bool
    {
        foreach ($ids as $id) {
            if ($this->usesMedia($id)) {
                return true;
            }
        }

        return false;
    }

    protected function createUrl(
        string $location,
        ?CarbonInterface $lastModificationDate,
        ?Model $model = null,
    ): Url {
        return $this->configureUrl(Url::create($location), $lastModificationDate, $model);
    }

    /** Apply the entry's defaults; a null date omits lastmod. */
    protected function configureUrl(Url $url, ?CarbonInterface $lastModificationDate, ?Model $model = null): Url
    {
        $this->applyLastModificationDate($url, $lastModificationDate);

        if ($url->changeFrequency === null && $this->changeFrequency !== null) {
            $url->setChangeFrequency($this->changeFrequency);
        }

        if ($url->priority === null && $this->priority !== null) {
            $url->setPriority($this->priority);
        }

        // Customizers can replace the tag, but the entry still owns its lastmod.
        return $this->applyLastModificationDate($this->customizeUrl($url, $model), $lastModificationDate);
    }

    private function applyLastModificationDate(Url $url, ?CarbonInterface $lastModificationDate): Url
    {
        if ($lastModificationDate === null) {
            $url->lastModificationDate = null;

            return $url;
        }

        return $url->setLastModificationDate($lastModificationDate);
    }

    protected function customizeUrl(Url $url, ?Model $model): Url
    {
        return $url;
    }
}
