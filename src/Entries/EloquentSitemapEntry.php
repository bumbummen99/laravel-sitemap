<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\KeyedSitemapEntry;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

abstract class EloquentSitemapEntry extends SitemapEntrySource implements KeyedSitemapEntry
{
    private const int CHUNK_SIZE = 1000;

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

    /**
     * Changes of the listed model outdate only its own URLs. Override to map changes of related
     * models, such as a renamed category, to the listed models they appear in.
     *
     * @param  string  $model  The class of the changed models, as recorded.
     * @param  list<string>  $keys
     * @return iterable<int|string>|null
     */
    public function outdatedItemKeys(string $model, array $keys): ?iterable
    {
        return is_a($model, $this->query()->getModel()::class, true) ? $keys : null;
    }

    /** @return iterable<Url> Final: builds render through urlsByItem(), so override that instead. */
    final public function urls(): iterable
    {
        foreach ($this->urlsByItem() as $urls) {
            yield from $urls;
        }
    }

    /**
     * @param  list<string>|null  $keys
     * @return iterable<int|string, list<Url>>
     */
    public function urlsByItem(?array $keys = null, ?string $afterKey = null): iterable
    {
        $models = $keys === null ? $this->modelsAfter($afterKey) : $this->modelsWithKeys($keys);

        foreach ($models as $model) {
            $key = $model->getKey();

            if (! is_int($key) && ! is_string($key)) {
                throw new LogicException('Sitemap models must have an integer or string key.');
            }

            yield $key => iterator_to_array($this->urlsForTag($this->getUrlForModel($model), $this->lastModificationDateFor($model), $model), false);
        }
    }

    /** @return iterable<Model> */
    private function modelsAfter(?string $afterKey): iterable
    {
        $query = $this->query()->useWritePdo();

        if ($afterKey !== null) {
            $model = $query->getModel();
            $query->where($model->getQualifiedKeyName(), '>', $model->getKeyType() === 'int' ? (int) $afterKey : $afterKey);
        }

        return $query->lazyById(self::CHUNK_SIZE);
    }

    /**
     * @param  list<string>  $keys
     * @return iterable<Model>
     */
    private function modelsWithKeys(array $keys): iterable
    {
        foreach (array_chunk($keys, self::CHUNK_SIZE) as $batch) {
            yield from $this->query()->useWritePdo()->whereKey($batch)->get();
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
