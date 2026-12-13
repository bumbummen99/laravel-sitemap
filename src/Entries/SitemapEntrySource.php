<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapEntryChanges;
use SkyRaptor\LaravelSitemap\Contracts\GroupedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\HasChangeStrategies;
use Spatie\Sitemap\Tags\Url;
use WeakMap;

abstract class SitemapEntrySource implements GroupedSitemapEntry, HasChangeStrategies
{
    use TracksSitemapEntryChanges;

    /** The group of child sitemaps listing the entry's URLs, e.g. 'pages'; null shares the size-based ones. */
    public ?string $sitemapGroup = null;

    /** @var WeakMap<Url, string>|null The group of each URL this entry created, by model. */
    private ?WeakMap $urlGroups = null;

    public ?float $priority = null;

    public ?string $changeFrequency = Url::CHANGE_FREQUENCY_MONTHLY;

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
        $url = $this->applyLastModificationDate($this->customizeUrl($url, $model), $lastModificationDate);
        $group = $model === null ? $this->sitemapGroup : $this->sitemapGroupFor($model);

        if ($group === null) {
            if ($this->urlGroups !== null) {
                unset($this->urlGroups[$url]);
            }
        } else {
            if ($this->urlGroups === null) {
                /** @var WeakMap<Url, string> $groups */
                $groups = new WeakMap;
                $this->urlGroups = $groups;
            }

            $this->urlGroups[$url] = $group;
        }

        return $url;
    }

    final public function sitemapGroup(Url $url): ?string
    {
        return $this->urlGroups !== null && $this->urlGroups->offsetExists($url) ? $this->urlGroups[$url] : $this->sitemapGroup;
    }

    /**
     * The group of child sitemaps listing the model's URLs, e.g. one per publication day:
     * 'posts-'.$model->published_at->format('Y-m-d'). Defaults to the entry's group.
     */
    protected function sitemapGroupFor(Model $model): ?string
    {
        return $this->sitemapGroup;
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
