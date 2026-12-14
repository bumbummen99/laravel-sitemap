<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Contracts\ChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\DependencyChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\DeploymentStrategy;
use SkyRaptor\LaravelSitemap\Contracts\EventDrivenStrategy;
use SkyRaptor\LaravelSitemap\Contracts\HasChangeStrategies;
use SkyRaptor\LaravelSitemap\Contracts\RelatedChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\SharedChangeStrategies;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry as SingleUrlEntry;

/**
 * @internal The configured entries and what each depends on: its own change strategies plus the
 * configured shared models and the shared strategies of integration packages.
 */
class SitemapEntries
{
    private const int MAX_STRATEGY_KEY_LENGTH = 191;

    /** @var array<non-empty-string, SitemapEntry> Instances reused to route changes. */
    private array $resolved = [];

    public function __construct(private readonly Container $container) {}

    /** @return list<non-empty-string> */
    private function classes(): array
    {
        $classes = config('laravel-sitemap.entries', []);

        if (! is_array($classes)) {
            throw new LogicException('Sitemap entries must be configured as an array of class names.');
        }

        foreach ($classes as $class) {
            if (! is_string($class) || $class === '') {
                throw new LogicException('Sitemap entries must be configured as class names.');
            }
        }

        return array_values($classes);
    }

    /**
     * Freshly resolved entries, so a build renders with the current state of each.
     *
     * @return array<non-empty-string, SitemapEntry> By class.
     */
    public function all(): array
    {
        $entries = [];

        foreach ($this->classes() as $class) {
            $entries[$class] ??= $this->resolve($class);
        }

        return $entries;
    }

    /** @param  non-empty-string  $class */
    public function get(string $class): SitemapEntry
    {
        return $this->resolved[$class] ??= $this->resolve($class);
    }

    /** @return list<ChangeStrategy> */
    public function strategies(SitemapEntry $entry): array
    {
        $strategies = $entry instanceof HasChangeStrategies ? $entry->changeStrategies() : [];

        if (! $entry instanceof SingleUrlEntry || $entry->modificationPage() === null) {
            return $strategies;
        }

        // The entry's own strategies take precedence over the shared ones for the classes they list.
        $own = $strategies;
        $ownModels = [];

        foreach ($own as $strategy) {
            if ($strategy instanceof EventDrivenStrategy) {
                array_push($ownModels, ...$strategy->models());
            }
        }

        $models = array_values(array_diff($this->sharedModels(), $ownModels));

        if ($models !== []) {
            $strategies[] = new EloquentModelChanges($models);
        }

        foreach ($this->sharedStrategies() as $shared) {
            array_push($strategies, ...$shared->strategies($own));
        }

        return $strategies;
    }

    /**
     * Identifies the shared strategies of integration packages, for caches of dependency declarations.
     */
    public function sharedFingerprint(): string
    {
        $fingerprints = [];

        foreach ($this->sharedStrategies() as $shared) {
            $fingerprints[] = [$shared::class, $shared->fingerprint()];
        }

        return hash('sha256', serialize($fingerprints));
    }

    /**
     * @template T of ChangeStrategy
     *
     * @param  class-string<T>  $type
     * @return list<T>
     */
    public function strategiesOf(SitemapEntry $entry, string $type): array
    {
        return array_values(array_filter(
            $this->strategies($entry),
            static fn (ChangeStrategy $strategy): bool => $strategy instanceof $type,
        ));
    }

    /** @return list<class-string<Model>> The models whose events the entry tracks. */
    public function models(SitemapEntry $entry): array
    {
        $models = [];

        foreach ($this->strategiesOf($entry, EventDrivenStrategy::class) as $strategy) {
            array_push($models, ...$strategy->models());
        }

        return array_values(array_unique($models));
    }

    private function resolve(string $class): SitemapEntry
    {
        $entry = $this->container->make($class);

        if (! $entry instanceof SitemapEntry) {
            throw new LogicException("Invalid sitemap entry: {$class} must implement ".SitemapEntry::class.'.');
        }

        $this->validate($entry);

        return $entry;
    }

    private function validate(SitemapEntry $entry): void
    {
        $keys = [];
        $recorded = false;

        foreach ($this->strategies($entry) as $strategy) {
            if (! $strategy instanceof DeploymentStrategy && ! $strategy instanceof EventDrivenStrategy
                && ! $strategy instanceof DependencyChangeStrategy && ! $strategy instanceof RelatedChangeStrategy) {
                throw new LogicException('Sitemap strategies must implement '.DeploymentStrategy::class.', '.EventDrivenStrategy::class.', '.DependencyChangeStrategy::class.' or '.RelatedChangeStrategy::class.'.');
            }

            $key = $strategy->key();

            if ($key === '' || strlen($key) > self::MAX_STRATEGY_KEY_LENGTH) {
                throw new LogicException('Sitemap strategy keys must contain between 1 and 191 bytes.');
            }

            $key = $strategy::class.'|'.$key;

            if (isset($keys[$key])) {
                throw new LogicException("Duplicate sitemap change strategy key [{$key}] on ".$entry::class.'.');
            }

            $keys[$key] = true;
            $recorded = $recorded || ! $strategy instanceof DeploymentStrategy;
        }

        // Recorded changes name the entry's page, so an entry without one could never be refreshed.
        if ($recorded && $entry->modificationPage() === null) {
            throw new LogicException('Missing sitemap modification page for '.$entry::class.', required by its model, dependency or related strategies.');
        }
    }

    /** @return list<class-string<Model>> */
    private function sharedModels(): array
    {
        $classes = config('laravel-sitemap.shared.models', []);

        if (! is_array($classes) || ! array_is_list($classes)) {
            throw new LogicException('Shared sitemap models must be a list of class names.');
        }

        foreach ($classes as $class) {
            if (! is_string($class) || ! is_a($class, Model::class, true)) {
                throw new LogicException('Invalid class in shared sitemap models.');
            }
        }

        return $classes;
    }

    /** @return list<SharedChangeStrategies> */
    private function sharedStrategies(): array
    {
        $shared = [];

        foreach ($this->container->tagged(SharedChangeStrategies::class) as $strategies) {
            if (! $strategies instanceof SharedChangeStrategies) {
                throw new LogicException('Services tagged '.SharedChangeStrategies::class.' must implement it.');
            }

            $shared[] = $strategies;
        }

        return $shared;
    }
}
