<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\ChangeStrategies\MediaChanges;
use SkyRaptor\LaravelSitemap\ChangeStrategies\SettingsChanges;
use SkyRaptor\LaravelSitemap\Contracts\EventDrivenStrategy;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;

/**
 * @internal Routes model, settings and media changes to the pages of the entries depending on them.
 */
class SitemapDependencies
{
    public function __construct(private readonly SitemapEntries $entries) {}

    /**
     * @param  'created'|'updated'|'deleted'  $event
     * @return list<array{page: string, model: class-string<Model>|null, keys: list<string>}>
     */
    public function changesForModel(Model $model, string $event): array
    {
        /** @var array<string, array{whole: bool, keys: array<string, true>}> $targets */
        $targets = [];

        foreach ($this->index()->entriesForModel($model::class) as $class) {
            $entry = $this->entries->get($class);
            $page = $entry->modificationPage();

            if ($page === null) {
                continue;
            }

            foreach ($this->strategiesFor($entry, $model::class, $event) as $strategy) {
                $targets[$page] ??= ['whole' => false, 'keys' => []];
                $keys = $strategy->affectedKeys($model, $event);

                if ($keys === null) {
                    $targets[$page]['whole'] = true;
                }

                foreach ($keys ?? [] as $key) {
                    $targets[$page]['keys'][(string) $key] = true;
                }
            }
        }

        $changes = [];

        foreach ($targets as $page => $target) {
            if ($target['whole']) {
                $changes[] = ['page' => $page, 'model' => null, 'keys' => []];
            } elseif ($target['keys'] !== []) {
                $changes[] = ['page' => $page, 'model' => $model::class, 'keys' => array_keys($target['keys'])];
            }
        }

        return $changes;
    }

    /**
     * @param  class-string<Model>  $model
     * @param  iterable<int|string>|null  $keys  Null when the changed keys are unknown.
     * @param  'created'|'updated'|'deleted'|null  $event  Limits routing to strategies listening to this event.
     */
    public function recordModelChanges(string $model, ?iterable $keys, ?string $connection = null, ?string $event = null): void
    {
        $pages = [];
        $wholePages = [];

        foreach ($this->index()->entriesForModel($model) as $class) {
            $entry = $this->entries->get($class);
            $page = $entry->modificationPage();

            foreach ($page === null ? [] : $this->strategiesFor($entry, $model, $event) as $strategy) {
                if ($strategy->affectsWholeEntry()) {
                    $wholePages[$page] = $page;
                } else {
                    $pages[$page] = $page;
                }
            }
        }

        if ($keys === null) {
            SitemapChanges::record(array_values($pages + $wholePages), $connection);

            return;
        }

        SitemapChanges::recordKeys(array_values($wholePages), $model, [], $connection);
        SitemapChanges::recordKeys(array_values(array_diff_key($pages, $wholePages)), $model, $keys, $connection);
    }

    /**
     * @param  class-string  $settings
     * @return list<string>
     */
    public function pagesForSettings(string $settings): array
    {
        return $this->pages($this->index()->entriesForSettings($settings));
    }

    /**
     * Media of the given owner models changed: entries tracking the owner see an update of those keys,
     * and the records and pages showing that media are refreshed.
     *
     * @param  class-string<Model>  $owner
     * @param  list<int|string>  $keys
     */
    public function recordMediaChanges(string $owner, array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $this->recordModelChanges($owner, $keys, event: 'updated');
        $this->recordMediaUserChanges($owner, $keys);
    }

    /**
     * Refreshes the records and pages showing media of the given owner models, without the owners themselves.
     *
     * @param  class-string<Model>  $owner
     * @param  list<int|string>  $keys
     */
    public function recordMediaUserChanges(string $owner, array $keys): void
    {
        if ($keys === []) {
            return;
        }

        foreach (app(SitemapMediaUsages::class)->modelsUsing($owner, $keys) as $model => $modelKeys) {
            $this->recordModelChanges($model, $modelKeys, event: 'updated');
        }

        SitemapChanges::record($this->pagesUsingMedia($owner, $keys));
    }

    /**
     * @param  class-string<Model>  $owner
     * @param  non-empty-list<int|string>  $keys
     * @return list<string>
     */
    public function pagesUsingMedia(string $owner, array $keys): array
    {
        $classes = [];

        foreach ($this->index()->entriesForMediaOwner($owner) as $class) {
            foreach ($this->entries->strategiesOf($this->entries->get($class), MediaChanges::class) as $strategy) {
                if (is_a($owner, $strategy->owner(), true) && $strategy->usesAny($keys)) {
                    $classes[] = $class;
                }
            }
        }

        return $this->pages($classes);
    }

    /** @return list<class-string<Model&UsesSitemapMedia>> Tracked models whose URLs show media. */
    public function modelsUsingMedia(): array
    {
        return array_values(array_filter(
            $this->index()->trackedModels(),
            static fn (string $model): bool => is_subclass_of($model, UsesSitemapMedia::class),
        ));
    }

    /**
     * @param  class-string<Model>  $model
     * @param  'created'|'updated'|'deleted'|null  $event
     * @return list<EventDrivenStrategy>
     */
    private function strategiesFor(SitemapEntry $entry, string $model, ?string $event): array
    {
        return array_values(array_filter(
            $this->entries->strategiesOf($entry, EventDrivenStrategy::class),
            static function (EventDrivenStrategy $strategy) use ($model, $event): bool {
                if ($event !== null && ! in_array($event, $strategy->events(), true)) {
                    return false;
                }

                foreach ($strategy->models() as $tracked) {
                    if (is_a($model, $tracked, true)) {
                        return true;
                    }
                }

                return false;
            },
        ));
    }

    /**
     * @param  list<non-empty-string>  $classes
     * @return list<string>
     */
    private function pages(array $classes): array
    {
        $pages = [];

        foreach (array_unique($classes) as $class) {
            if (($page = $this->entries->get($class)->modificationPage()) !== null) {
                $pages[] = $page;
            }
        }

        return array_values(array_unique($pages));
    }

    /**
     * Dependency declarations are cached per process, so entries are resolved only for matching changes.
     */
    private function index(): SitemapChangeIndex
    {
        $key = hash('sha256', serialize([
            config('laravel-sitemap.entries'),
            config('laravel-sitemap.shared'),
            config('laravel-sitemap.release'),
        ]));

        return SitemapChangeIndex::remember($key, function (): SitemapChangeIndex {
            $byModel = [];
            $bySettings = [];
            $byMediaOwner = [];

            foreach ($this->entries->all() as $class => $entry) {
                foreach ($this->entries->models($entry) as $model) {
                    $byModel[$model][] = $class;
                }

                foreach ($this->entries->strategiesOf($entry, SettingsChanges::class) as $strategy) {
                    foreach ($strategy->settings() as $settings) {
                        $bySettings[$settings][] = $class;
                    }
                }

                foreach ($this->entries->strategiesOf($entry, MediaChanges::class) as $strategy) {
                    $byMediaOwner[$strategy->owner()][] = $class;
                }
            }

            return new SitemapChangeIndex($byModel, $bySettings, $byMediaOwner);
        });
    }
}
