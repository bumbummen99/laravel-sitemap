<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use SkyRaptor\LaravelSitemap\Support\MediaOwners;

/** Records changes Eloquent events cannot observe, such as bulk writes and media changes. */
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

    /** Media of a model of the single configured media owner changed. */
    public function mediaChanged(int|string $key): void
    {
        $this->ownerMediaChanged(MediaOwners::fromConfiguration()->single(), [$key]);
    }

    /**
     * Media of the given owner models changed. Entries tracking the owner, records using its media
     * (UsesSitemapMedia) and entries with a matching MediaChanges strategy are refreshed.
     *
     * @param  class-string<Model>  $owner
     * @param  list<int|string>  $keys
     */
    public function ownerMediaChanged(string $owner, array $keys): void
    {
        $this->dependencies->recordMediaChanges($owner, $keys);
    }

    /** Refresh media usage and sitemap changes after a record's media associations change outside model events. */
    public function mediaUsageChanged(Model&UsesSitemapMedia $model): void
    {
        $key = $model->getKey();

        if (! is_int($key) && (! is_string($key) || $key === '' || strlen($key) > SitemapChanges::MAX_KEY_LENGTH)) {
            throw new LogicException('A persisted record with a supported key is required to refresh sitemap media usage.');
        }

        app(SitemapMediaUsages::class)->sync([$model]);
        $this->dependencies->recordModelChanges($model::class, [$key], $model->getConnectionName(), 'updated');
    }
}
