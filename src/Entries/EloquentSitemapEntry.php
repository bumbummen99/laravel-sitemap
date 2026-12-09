<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

abstract class EloquentSitemapEntry extends SitemapEntrySource
{
    /** @return Builder<covariant Model> */
    abstract protected function query(): Builder;

    /** @return string|Url|iterable<string|Url> */
    protected function getUrlForModel(Model $model): string|Url|iterable
    {
        if ($model instanceof Sitemapable) {
            return $model->toSitemapTag();
        }

        throw new LogicException('Sitemap models must implement '.Sitemapable::class.' or override getUrlForModel().');
    }

    /** @return list<Builder<covariant Model>> */
    protected function trackedModelQueries(): array
    {
        $query = $this->query();

        return in_array($query->getModel()::class, $this->trackedModels(), true) ? [$query] : [];
    }

    /** @return iterable<Url> */
    public function urls(): iterable
    {
        foreach ($this->query()->useWritePdo()->lazyById(1000) as $model) {
            yield from $this->urlsForTag($this->getUrlForModel($model), $this->lastModificationDateFor($model), $model);
        }
    }

    /** The model's lastmod; defaults to updated_at. Return null to omit it, or override to supply a baseline. */
    protected function lastModificationDateFor(Model $model): ?CarbonInterface
    {
        $updatedAt = $model->getAttribute('updated_at');

        return $updatedAt instanceof CarbonInterface ? $updatedAt : null;
    }

    /** @return iterable<Url> */
    private function urlsForTag(mixed $tag, ?CarbonInterface $lastModified, Model $model): iterable
    {
        if (is_string($tag)) {
            if (trim($tag) !== '') {
                yield $this->createUrl($tag, $lastModified, $model);
            }

            return;
        }

        if ($tag instanceof Url) {
            yield $this->configureUrl($tag, $lastModified, $model);

            return;
        }

        if (is_iterable($tag)) {
            foreach ($tag as $nestedTag) {
                yield from $this->urlsForTag($nestedTag, $lastModified, $model);
            }

            return;
        }

        throw new LogicException('Sitemap model tags must contain only URLs or Spatie URL tags.');
    }
}
