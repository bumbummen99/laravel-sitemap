<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSitemapEntry;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry as SingleUrlEntry;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;

class LaravelSitemap
{
    /** @var array<string, bool> Trait checks run on every tracked model event, so remember them. */
    private array $usesTrait = [];

    public function __construct(private readonly Container $container) {}

    /** @return list<SitemapEntry> */
    public function entries(): array
    {
        $entries = config('laravel-sitemap.entries', []);

        if (! is_array($entries)) {
            throw new LogicException('Sitemap entries must be configured as an array of class names.');
        }

        $resolved = [];

        foreach ($entries as $entry) {
            if (! is_string($entry) || $entry === '') {
                throw new LogicException('Sitemap entries must be configured as class names.');
            }

            $instance = $this->container->make($entry);

            if (! $instance instanceof SitemapEntry) {
                throw new LogicException("Invalid sitemap entry: {$entry} must implement ".SitemapEntry::class.'.');
            }

            if ($instance instanceof TrackedSitemapEntry) {
                $this->validateTracking($instance);
            }

            $resolved[] = $instance;
        }

        return $resolved;
    }

    /**
     * @param  'created'|'updated'|'deleted'  $event
     * @return list<string>
     */
    public function pagesForModel(Model $model, string $event): array
    {
        return $this->trackedPages(fn (TrackedSitemapEntry $entry): bool => $this->tracksModel($entry, $model::class)
            && $entry->shouldTrackModelChange($model, $event));
    }

    /**
     * Record a bulk write without requiring the caller to know which pages use the model.
     *
     * @param  class-string<Model>  $model
     * @param  iterable<int|string>|null  $keys
     */
    public function modelsChanged(string $model, ?iterable $keys = null, ?string $connection = null): void
    {
        $pages = $this->trackedPages(fn (TrackedSitemapEntry $entry): bool => $this->tracksModel($entry, $model));

        if ($keys === null) {
            SitemapChanges::record($pages, $connection);
        } else {
            SitemapChanges::recordKeys($pages, $model, $keys, $connection);
        }
    }

    /** @param class-string<Model> $model */
    private function tracksModel(TrackedSitemapEntry $entry, string $model): bool
    {
        foreach ($this->modelsForEntry($entry) as $trackedModel) {
            if (is_a($model, $trackedModel, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<class-string<Model>> */
    public function modelsForEntry(TrackedSitemapEntry $entry): array
    {
        return array_values(array_unique([...$entry->trackedModels(), ...$this->sharedClasses($entry, 'models')]));
    }

    /** @return list<class-string> */
    private function settingsForEntry(TrackedSitemapEntry $entry): array
    {
        return array_values(array_unique([...$entry->trackedSettings(), ...$this->sharedClasses($entry, 'settings')]));
    }

    /**
     * @param  'models'|'settings'  $type
     * @return ($type is 'models' ? list<class-string<Model>> : list<class-string>)
     */
    private function sharedClasses(TrackedSitemapEntry $entry, string $type): array
    {
        if (! $entry instanceof SingleUrlEntry || $entry->modificationPage() === null) {
            return [];
        }

        $classes = config("laravel-sitemap.shared.{$type}", []);

        if (! is_array($classes) || ! array_is_list($classes)) {
            throw new LogicException("Shared sitemap {$type} must be a list of class names.");
        }

        foreach ($classes as $class) {
            if (! is_string($class) || ! class_exists($class) || ($type === 'models' && ! is_a($class, Model::class, true))) {
                throw new LogicException("Invalid class in shared sitemap {$type}.");
            }
        }

        return $classes;
    }

    /**
     * @param  class-string  $settingsClass
     * @return list<string>
     */
    public function pagesForSettings(string $settingsClass): array
    {
        return $this->trackedPages(function (TrackedSitemapEntry $entry) use ($settingsClass): bool {
            foreach ($this->settingsForEntry($entry) as $settings) {
                if (is_a($settingsClass, $settings, true)) {
                    return true;
                }
            }

            return false;
        });
    }

    public function mediaChanged(int|string $id): void
    {
        $this->mediaItemsChanged([$id]);
    }

    /** @param list<int|string> $ids */
    public function mediaItemsChanged(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        SitemapChanges::record($this->trackedPages(static function (TrackedSitemapEntry $entry) use ($ids): bool {
            if ($entry instanceof SitemapEntrySource) {
                return $entry->usesAnyMedia($ids);
            }

            foreach ($ids as $id) {
                if ($entry->usesMedia($id)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * @param  Closure(TrackedSitemapEntry): bool  $matches
     * @return list<string>
     */
    private function trackedPages(Closure $matches): array
    {
        $pages = [];

        foreach ($this->entries() as $entry) {
            if (! $entry instanceof TrackedSitemapEntry) {
                continue;
            }

            $page = $entry->modificationPage();

            if ($page !== null && $matches($entry)) {
                $pages[] = $page;
            }
        }

        return array_values(array_unique($pages));
    }

    private function validateTracking(TrackedSitemapEntry $entry): void
    {
        $models = $this->modelsForEntry($entry);
        $settingsClasses = $this->settingsForEntry($entry);

        if ($entry->modificationPage() === null && ($models !== [] || $settingsClasses !== [])) {
            throw new LogicException('Missing sitemap modification page for '.$entry::class);
        }

        if ($settingsClasses !== [] && ! config('laravel-sitemap.settings_integration')) {
            throw new LogicException('Enable the settings integration to track settings.');
        }

        foreach ($settingsClasses as $settingsClass) {
            if (! is_a($settingsClass, TrackedSettings::class, true)
                || ! $this->usesTrait($settingsClass, TracksSitemapSettings::class)) {
                throw new LogicException("Tracked settings {$settingsClass} must implement ".TrackedSettings::class.' and use '.TracksSitemapSettings::class.'.');
            }
        }
    }

    private function usesTrait(string $class, string $trait): bool
    {
        return $this->usesTrait[$class.'|'.$trait] ??= in_array($trait, class_uses_recursive($class), true);
    }
}
