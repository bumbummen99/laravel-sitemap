<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Eloquent\Model;

/** Records changes Eloquent events cannot observe, such as bulk writes and related-data changes. */
class LaravelSitemap
{
    public function __construct(private readonly SitemapDependencies $dependencies) {}

    /**
     * Record a bulk write without requiring the caller to know which pages use the model.
     *
     * @param  class-string<Model>  $model
     * @param  iterable<int|string>|null  $keys  Null when the changed keys are unknown.
     */
    public function modelsChanged(string $model, ?iterable $keys = null, ?string $connection = null): void
    {
        $this->dependencies->recordModelChanges($model, $keys, $connection);
    }

    /**
     * Related data of the given owner models changed. Refreshes owner URLs, records found by
     * RelatedModelUsageIndex implementations, and entries with a matching RelatedChangeStrategy.
     *
     * @param  class-string<Model>  $owner
     * @param  list<int|string>  $keys
     */
    public function relatedChanged(string $owner, array $keys): void
    {
        $this->dependencies->recordRelatedChanges($owner, $keys);
    }

    /**
     * Like relatedChanged(), but leaves the owners' own URLs alone, e.g. when the owner models were
     * saved and their model events already recorded them.
     *
     * @param  class-string<Model>  $owner
     * @param  list<int|string>  $keys
     */
    public function relatedDependentsChanged(string $owner, array $keys): void
    {
        $this->dependencies->recordRelatedUserChanges($owner, $keys);
    }

    /** @return list<class-string<Model>> Models tracked by the configured entries. */
    public function trackedModels(): array
    {
        return $this->dependencies->trackedModels();
    }
}
