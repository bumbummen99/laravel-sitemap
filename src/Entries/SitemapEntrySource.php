<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use Spatie\Sitemap\Tags\Url;

abstract class SitemapEntrySource
{
    /** Entries sharing a page also share its change revision. */
    public const ?string MODIFICATION_PAGE = null;

    public const bool UPDATED_ON_DEPLOYMENT = false;

    /** @var list<class-string<Model>> */
    public const array TRACKED_MODELS = [];

    /** @var list<class-string> */
    public const array TRACKED_SETTINGS = [];

    public ?float $priority = null;

    public ?string $changeFrequency = Url::CHANGE_FREQUENCY_MONTHLY;

    public function usesMedia(int|string $id): bool
    {
        return false;
    }

    /** Filter observed model changes. The observer passes `saved` or `deleted`. */
    public function shouldTrackModelChange(Model $model, string $event): bool
    {
        return true;
    }

    public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface
    {
        if (static::MODIFICATION_PAGE === null) {
            return $lastDeployment;
        }

        $modified = $this->recordedModificationDate();

        if ($modified !== null) {
            return static::UPDATED_ON_DEPLOYMENT ? $modified->max($lastDeployment) : $modified;
        }

        return $this->latestTrackedModelModification($lastDeployment);
    }

    /** @return iterable<Url> */
    abstract public function urls(CarbonInterface $lastDeployment): iterable;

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

    private function recordedModificationDate(): ?CarbonInterface
    {
        return PageModification::query()
            ->useWritePdo()
            ->whereKey(static::MODIFICATION_PAGE)
            ->first()
            ?->last_modified_at;
    }

    private function latestTrackedModelModification(CarbonInterface $lastDeployment): CarbonInterface
    {
        $latest = $lastDeployment;
        $queriesByModel = $this->trackedModelQueriesByModel();

        foreach (static::TRACKED_MODELS as $model) {
            $updated = ($queriesByModel[$model] ?? $model::query())
                ->useWritePdo()
                ->latest('updated_at')
                ->value('updated_at');

            if ($updated !== null) {
                $latest = $latest->max($updated);
            }
        }

        return $latest;
    }

    /** @return array<class-string<Model>, Builder<covariant Model>> */
    private function trackedModelQueriesByModel(): array
    {
        $customQueries = [];

        foreach ($this->trackedModelQueries() as $query) {
            $model = $query->getModel()::class;

            if (! in_array($model, static::TRACKED_MODELS, true) || isset($customQueries[$model])) {
                throw new LogicException("Invalid or duplicate sitemap query for {$model}.");
            }

            $customQueries[$model] = $query;
        }

        return $customQueries;
    }

    /**
     * Override the cold-start timestamp query for a tracked model. Supply at most one query per model.
     *
     * @return list<Builder<covariant Model>>
     */
    protected function trackedModelQueries(): array
    {
        return [];
    }
}
