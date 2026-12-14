<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Holds dependency declarations only, so the index can be reused safely across requests
 * handled by the same PHP process without retaining entry instances or their closures.
 */
final class SitemapChangeIndex
{
    private static ?self $current = null;

    private static ?string $currentKey = null;

    /** @var array<class-string<Model>, list<non-empty-string>> */
    private array $entriesByModel = [];

    /** @var array<class-string, list<non-empty-string>> */
    private array $entriesByDependency = [];

    /** @var array<class-string<Model>, list<non-empty-string>> */
    private array $entriesByRelatedOwner;

    /** @var array<class-string<Model>, list<non-empty-string>> */
    private array $modelMatches = [];

    /** @var array<class-string, list<non-empty-string>> */
    private array $dependencyMatches = [];

    /** @var array<class-string<Model>, list<non-empty-string>> */
    private array $relatedOwnerMatches = [];

    /**
     * @param  array<class-string<Model>, list<non-empty-string>>  $entriesByModel
     * @param  array<class-string, list<non-empty-string>>  $entriesByDependency
     * @param  array<class-string<Model>, list<non-empty-string>>  $entriesByRelatedOwner
     */
    public function __construct(array $entriesByModel, array $entriesByDependency, array $entriesByRelatedOwner)
    {
        $this->entriesByModel = $entriesByModel;
        $this->entriesByDependency = $entriesByDependency;
        $this->entriesByRelatedOwner = $entriesByRelatedOwner;
    }

    /** @param Closure(): self $build */
    public static function remember(string $key, Closure $build): self
    {
        if (self::$currentKey !== $key || self::$current === null) {
            self::$current = $build();
            self::$currentKey = $key;
        }

        return self::$current;
    }

    /**
     * @param  class-string<Model>  $model
     * @return list<non-empty-string>
     */
    public function entriesForModel(string $model): array
    {
        return $this->modelMatches[$model] ??= $this->matchingEntries($model, $this->entriesByModel);
    }

    /**
     * @param  class-string  $dependency
     * @return list<non-empty-string>
     */
    public function entriesForDependency(string $dependency): array
    {
        return $this->dependencyMatches[$dependency] ??= $this->matchingEntries($dependency, $this->entriesByDependency);
    }

    /** @return list<class-string<Model>> */
    public function trackedModels(): array
    {
        return array_keys($this->entriesByModel);
    }

    /**
     * @param  class-string<Model>  $owner
     * @return list<non-empty-string>
     */
    public function entriesForRelatedOwner(string $owner): array
    {
        return $this->relatedOwnerMatches[$owner] ??= $this->matchingEntries($owner, $this->entriesByRelatedOwner);
    }

    /**
     * @param  class-string  $class
     * @param  array<class-string, list<non-empty-string>>  $dependencies
     * @return list<non-empty-string>
     */
    private function matchingEntries(string $class, array $dependencies): array
    {
        $entries = [];

        foreach ($dependencies as $dependency => $targets) {
            if (is_a($class, $dependency, true)) {
                array_push($entries, ...$targets);
            }
        }

        return array_values(array_unique($entries));
    }
}
