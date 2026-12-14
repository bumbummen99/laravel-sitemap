<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;

class SitemapChanges
{
    /** Longer keys cannot be stored; their models' entries are re-rendered as a whole. */
    public const int MAX_KEY_LENGTH = 191;

    /**
     * Record changed pages and request an incremental rebuild in the caller's transaction, if any.
     * An empty list means no pages changed. In queue mode a debounced rebuild is dispatched after commit.
     *
     * @param  list<string>  $pages
     */
    public static function record(array $pages, ?string $connection = null): void
    {
        if ($pages !== []) {
            self::request($pages, $connection, full: false);
        }
    }

    /**
     * Record a change of the given class on every page whose entry depends on it through a
     * DependencyChangeStrategy.
     *
     * @param  class-string  $dependency
     */
    public static function recordDependencyChange(string $dependency, ?string $connection = null): void
    {
        self::record(app(SitemapDependencies::class)->pagesForDependency($dependency), $connection);
    }

    /**
     * Identifies the committed and pending revisions of the pages depending on the given class,
     * e.g. to tell whether a cached copy of it is still current.
     *
     * @param  class-string  $dependency
     */
    public static function dependencyRevision(string $dependency): string
    {
        $pages = app(SitemapDependencies::class)->pagesForDependency($dependency);

        if ($pages === []) {
            throw new LogicException("No sitemap pages depend on {$dependency}.");
        }

        $versions = PageModification::versionsFor($pages);
        $revision = [];

        foreach ($pages as $page) {
            $revision[] = [$page, $versions[$page] ?? 0];
        }

        return hash('sha256', json_encode($revision, JSON_THROW_ON_ERROR));
    }

    /**
     * Record changed models by key, e.g. after a bulk update or direct SQL, so builds re-render
     * only their URLs. Keys that cannot be stored change their pages as a whole.
     *
     * @param  list<string>  $pages
     * @param  class-string<Model>  $model
     * @param  iterable<mixed>  $keys
     */
    public static function recordKeys(array $pages, string $model, iterable $keys, ?string $connection = null): void
    {
        if ($pages === []) {
            return;
        }

        $storable = [];
        $whole = false;

        foreach ($keys as $key) {
            if (is_int($key) || (is_string($key) && $key !== '' && strlen($key) <= self::MAX_KEY_LENGTH)) {
                $storable[(string) $key] = true;
            } elseif ($key !== null) {
                $whole = true;
            }
        }

        $storable = $whole ? [] : array_map(strval(...), array_keys($storable));

        self::request($pages, $connection, full: false, model: $storable === [] ? null : $model, keys: $storable);
    }

    public static function requestFullRebuild(): void
    {
        self::request([], null, full: true);
    }

    /**
     * Re-render after a deployment: every entry that does not list models, since those are cheap and
     * may use the deployment date, and an entry listing models only if its fingerprint changed.
     */
    public static function requestDeploymentRebuild(): void
    {
        self::requestRebuild(deployment: true, entryKeys: []);
    }

    /**
     * Re-render the given configured entries as a whole without changing any page date, e.g. after
     * changing URL logic the entry fingerprint does not cover.
     *
     * @param  list<class-string<SitemapEntry>>  $entries
     */
    public static function requestEntryRebuild(array $entries): void
    {
        if ($entries !== []) {
            self::requestRebuild(deployment: false, entryKeys: array_map(SitemapPlanner::entryKey(...), $entries));
        }
    }

    /** @param  list<string>  $entryKeys */
    private static function requestRebuild(bool $deployment, array $entryKeys): void
    {
        $database = DB::connection();
        $queued = GenerationMode::fromConfiguration() === GenerationMode::Queue;

        $database->transaction(function () use ($database, $deployment, $entryKeys, $queued): void {
            SitemapChange::recordRebuild($database->getName(), $deployment, $entryKeys);

            if ($queued) {
                self::dispatchAfterCommit($database);
            }
        });
    }

    /**
     * @param  list<string>  $pages
     * @param  class-string<Model>|null  $model
     * @param  list<string>  $keys
     */
    private static function request(array $pages, ?string $connection, bool $full, ?string $model = null, array $keys = []): void
    {
        $database = DB::connection($connection);
        $queued = GenerationMode::fromConfiguration() === GenerationMode::Queue;

        if ($database->getName() !== DB::getDefaultConnection()) {
            throw new LogicException('Sitemap changes must use the default database connection.');
        }

        $database->transaction(function () use ($pages, $database, $full, $model, $keys, $queued): void {
            SitemapChange::record($database->getName(), $pages, $full, $model, $keys);

            if ($queued) {
                self::dispatchAfterCommit($database);
            }
        });
    }

    private static function dispatchAfterCommit(Connection $database): void
    {
        $delay = GenerateSitemap::debounceSeconds();

        $database->afterCommit(static function () use ($delay): void {
            app(SitemapSnapshotCache::class)->recordChange();
            GenerateSitemap::dispatch()->delay($delay);
        });
    }
}
