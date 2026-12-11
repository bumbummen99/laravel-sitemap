<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Concerns;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapDeployment;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;

trait TracksSitemapEntryChanges
{
    public function modificationPage(): ?string
    {
        return null;
    }

    /** @return list<class-string<Model>> */
    public function trackedModels(): array
    {
        return [];
    }

    /** @return list<class-string> */
    public function trackedSettings(): array
    {
        return [];
    }

    public function usesMedia(int|string $id): bool
    {
        return false;
    }

    public function shouldTrackModelChange(Model $model, string $event): bool
    {
        return true;
    }

    /**
     * The recorded page modification, or on cold start the latest tracked model update. Null when
     * neither is known; override to supply a baseline, e.g. for content shipped with a deployment.
     */
    public function getLastModificationDate(): ?CarbonInterface
    {
        $page = $this->modificationPage();

        if ($page !== null && ($recorded = PageModification::lastModifiedAtFor($page)) !== null) {
            return $recorded;
        }

        $latest = $page === null ? null : $this->latestTrackedModelModification();
        $baseline = $this instanceof SitemapEntry && config('laravel-sitemap.deployment_baseline')
            ? SitemapDeployment::lastDeployedAt()
            : null;

        return $baseline === null ? $latest : ($latest?->max($baseline) ?? $baseline);
    }

    private function latestTrackedModelModification(): ?CarbonInterface
    {
        $latest = null;
        $models = app(LaravelSitemap::class)->modelsForEntry($this);
        $queriesByModel = $this->trackedModelQueriesByModel($models);

        foreach ($models as $model) {
            $updated = ($queriesByModel[$model] ?? $model::query())
                ->useWritePdo()
                ->latest('updated_at')
                ->value('updated_at');

            if ($updated !== null) {
                $updated = CarbonImmutable::parse($updated);
                $latest = $latest?->max($updated) ?? $updated;
            }
        }

        return $latest;
    }

    /**
     * @param  list<class-string<Model>>  $models
     * @return array<class-string<Model>, Builder<covariant Model>>
     */
    private function trackedModelQueriesByModel(array $models): array
    {
        $customQueries = [];

        foreach ($this->trackedModelQueries() as $query) {
            $model = $query->getModel()::class;

            if (! in_array($model, $models, true) || isset($customQueries[$model])) {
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
