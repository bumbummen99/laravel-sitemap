<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Models\PageModification;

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

    public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface
    {
        $page = $this->modificationPage();

        if ($page === null) {
            return $lastDeployment;
        }

        $modified = PageModification::lastModifiedAtFor($page);

        if ($modified === null) {
            return $this->latestTrackedModelModification($lastDeployment);
        }

        return $this->updatedOnDeployment() ? $modified->max($lastDeployment) : $modified;
    }

    protected function updatedOnDeployment(): bool
    {
        return false;
    }

    private function latestTrackedModelModification(CarbonInterface $lastDeployment): CarbonInterface
    {
        $latest = $lastDeployment;
        $models = $this->trackedModels();
        $queriesByModel = $this->trackedModelQueriesByModel($models);

        foreach ($models as $model) {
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
