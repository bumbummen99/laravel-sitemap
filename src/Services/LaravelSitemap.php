<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSitemapEntry;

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
        return $this->trackedPages(static function (TrackedSitemapEntry $entry) use ($model, $event): bool {
            foreach ($entry->trackedModels() as $trackedModel) {
                if ($model instanceof $trackedModel) {
                    return $entry->shouldTrackModelChange($model, $event);
                }
            }

            return false;
        });
    }

    /**
     * @param  class-string  $settingsClass
     * @return list<string>
     */
    public function pagesForSettings(string $settingsClass): array
    {
        return $this->trackedPages(static function (TrackedSitemapEntry $entry) use ($settingsClass): bool {
            foreach ($entry->trackedSettings() as $settings) {
                if (is_a($settingsClass, $settings, true)) {
                    return true;
                }
            }

            return false;
        });
    }

    public function mediaChanged(int|string $id): void
    {
        SitemapChanges::record($this->trackedPages(static fn (TrackedSitemapEntry $entry): bool => $entry->usesMedia($id)));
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
        $models = $entry->trackedModels();
        $settingsClasses = $entry->trackedSettings();

        if ($entry->modificationPage() === null && ($models !== [] || $settingsClasses !== [])) {
            throw new LogicException('Missing sitemap modification page for '.$entry::class);
        }

        foreach ($models as $model) {
            if (! $this->usesTrait($model, TracksSitemapChanges::class)) {
                throw new LogicException("Tracked sitemap model {$model} must use ".TracksSitemapChanges::class.'.');
            }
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
