<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use SkyRaptor\LaravelSitemap\Models\SitemapMediaUsage;
use WeakMap;

/** @internal */
class SitemapMediaUsages
{
    private const int LOOKUP_BATCH_SIZE = 1000;

    /** @var WeakMap<Model, array{signature: string, model_key: ?string}> */
    private WeakMap $beforeUpdate;

    public function __construct()
    {
        $this->beforeUpdate = new WeakMap;
    }

    /** @param  Model&UsesSitemapMedia  $model */
    public function rememberBeforeUpdate(Model $model): void
    {
        $before = clone $model;
        $before->setRawAttributes($model->getRawOriginal(), true);
        $before->unsetRelations();

        $this->beforeUpdate[$model] = [
            'signature' => serialize($this->usageRows($before)),
            'model_key' => $this->storableKey($before->getKey()),
        ];
    }

    /** @param  Model&UsesSitemapMedia  $model */
    public function syncIfChanged(Model $model): void
    {
        if ($this->wasRestored($model)) {
            $this->sync([$model]);

            return;
        }

        if (! isset($this->beforeUpdate[$model])) {
            $this->sync([$model]);

            return;
        }

        $before = $this->beforeUpdate[$model];
        unset($this->beforeUpdate[$model]);

        $key = $this->storableKey($model->getKey());

        if ($before['signature'] !== serialize($this->usageRows($model)) || $before['model_key'] !== $key) {
            $previousKeys = $before['model_key'] === null ? [] : [$model::class => [$before['model_key']]];
            $this->syncWithPreviousKeys([$model], $previousKeys);
        }
    }

    private function wasRestored(Model $model): bool
    {
        return method_exists($model, 'getDeletedAtColumn')
            && method_exists($model, 'trashed')
            && $model->wasChanged($model->getDeletedAtColumn())
            && ! $model->trashed();
    }

    /**
     * Replaces the indexed media of the given records with their current usage.
     *
     * @param  iterable<Model&UsesSitemapMedia>  $models
     */
    public function sync(iterable $models): void
    {
        $this->syncWithPreviousKeys($models, []);
    }

    /**
     * @param  iterable<Model&UsesSitemapMedia>  $models
     * @param  array<class-string<Model>, list<string>>  $previousKeysByModel
     */
    private function syncWithPreviousKeys(iterable $models, array $previousKeysByModel): void
    {
        $wanted = [];
        $keysByModel = [];

        foreach ($previousKeysByModel as $model => $keys) {
            $keysByModel[$model] = $keys;
        }

        foreach ($models as $model) {
            $this->ensureDefaultConnection($model);
            $key = $this->storableKey($model->getKey());

            if ($key === null) {
                continue;
            }

            $keysByModel[$model::class][] = $key;

            foreach ($this->usageRows($model) as $row) {
                $wanted[serialize($row)] = $row;
            }
        }

        foreach ($keysByModel as $model => $keys) {
            foreach (array_chunk(array_values(array_unique($keys)), self::LOOKUP_BATCH_SIZE) as $chunk) {
                $stale = [];

                foreach (SitemapMediaUsage::query()->where('model', $model)->whereIn('model_key', $chunk)
                    ->get(['id', 'model', 'model_key', 'media', 'media_key']) as $usage) {
                    $row = $usage->only(['model', 'model_key', 'media', 'media_key']);

                    if (isset($wanted[serialize($row)])) {
                        unset($wanted[serialize($row)]);
                    } else {
                        $stale[] = $usage->getKey();
                    }
                }

                if ($stale !== []) {
                    SitemapMediaUsage::query()->whereKey($stale)->delete();
                }
            }
        }

        if ($wanted === []) {
            return;
        }

        foreach (array_chunk(array_values($wanted), self::LOOKUP_BATCH_SIZE) as $rows) {
            SitemapMediaUsage::query()->insertOrIgnore($rows);
        }
    }

    public function forget(Model $model): void
    {
        unset($this->beforeUpdate[$model]);
        $this->ensureDefaultConnection($model);

        $keys = array_filter([
            $this->storableKey($model->getKey()),
            $this->storableKey($model->getRawOriginal($model->getKeyName())),
        ], static fn (?string $key): bool => $key !== null);

        if ($keys !== []) {
            SitemapMediaUsage::query()->where('model', $model::class)->whereIn('model_key', array_unique($keys))->delete();
        }
    }

    /**
     * @param  class-string<Model>  $media
     * @param  list<int|string>  $mediaKeys
     * @return array<class-string<Model>, list<string>> Keys of the records using the media, per model class.
     */
    public function modelsUsing(string $media, array $mediaKeys): array
    {
        $models = [];

        foreach (array_chunk(array_map(strval(...), $mediaKeys), self::LOOKUP_BATCH_SIZE) as $chunk) {
            foreach (SitemapMediaUsage::query()->where('media', $media)->whereIn('media_key', $chunk)
                ->distinct()->get(['model', 'model_key']) as $usage) {
                $model = $usage->getAttribute('model');
                $key = $usage->getAttribute('model_key');

                if (is_string($model) && is_a($model, Model::class, true) && is_string($key)) {
                    $models[$model][$key] = $key;
                }
            }
        }

        return array_map(array_values(...), $models);
    }

    /**
     * @param  Model&UsesSitemapMedia  $model
     * @return list<array{model: class-string<Model>, model_key: string, media: class-string<Model>, media_key: string}>
     */
    private function usageRows(Model $model): array
    {
        $model = clone $model;
        $model->unsetRelations();
        $this->ensureDefaultConnection($model);
        $modelKey = $this->storableKey($model->getKey());

        if ($modelKey === null) {
            return [];
        }

        $rows = [];

        foreach ($model->sitemapMediaUsage() as $media => $mediaKeys) {
            if (! is_subclass_of($media, Model::class)) {
                throw new LogicException('Invalid sitemap media usage on '.$model::class.': keys must be media owner model classes.');
            }

            foreach ($mediaKeys as $mediaKey) {
                if (($mediaKey = $this->storableKey($mediaKey)) !== null) {
                    $row = ['model' => $model::class, 'model_key' => $modelKey, 'media' => $media, 'media_key' => $mediaKey];
                    $rows[serialize($row)] = $row;
                }
            }
        }

        ksort($rows);

        return array_values($rows);
    }

    private function storableKey(mixed $key): ?string
    {
        if (is_int($key) || (is_string($key) && $key !== '' && strlen($key) <= SitemapChanges::MAX_KEY_LENGTH)) {
            return (string) $key;
        }

        return null;
    }

    private function ensureDefaultConnection(Model $model): void
    {
        if ($model->getConnection()->getName() !== DB::getDefaultConnection()) {
            throw new LogicException('Records using sitemap media must use the default database connection.');
        }
    }
}
