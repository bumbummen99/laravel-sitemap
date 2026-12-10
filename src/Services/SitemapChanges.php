<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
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
     * Record a changed model, so builds re-render only its URLs in entries that list this model.
     *
     * @param  list<string>  $pages
     */
    public static function recordModel(array $pages, Model $model): void
    {
        if ($pages === []) {
            return;
        }

        $keys = [];

        // A changed primary key outdates the URLs rendered for the old key too.
        foreach ([$model->getKey(), $model->getOriginal($model->getKeyName())] as $key) {
            if (is_int($key) || (is_string($key) && $key !== '' && strlen($key) <= self::MAX_KEY_LENGTH)) {
                $keys[] = (string) $key;
            }
        }

        self::request($pages, $model->getConnectionName(), full: false, model: $keys === [] ? null : $model::class, keys: $keys);
    }

    public static function requestFullRebuild(): void
    {
        self::request([], null, full: true);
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

        $delay = $queued ? GenerateSitemap::debounceSeconds() : 0;

        $database->transaction(function () use ($pages, $database, $full, $model, $keys, $queued, $delay): void {
            SitemapChange::record($database->getName(), $pages, $full, $model, $keys);

            if ($queued) {
                $database->afterCommit(static function () use ($delay): void {
                    app(SitemapSnapshotCache::class)->recordChange();
                    GenerateSitemap::dispatch()->delay($delay);
                });
            }
        });
    }
}
