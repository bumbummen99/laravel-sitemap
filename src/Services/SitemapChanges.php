<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;

class SitemapChanges
{
    /**
     * Record changed pages and request an incremental rebuild in the caller's transaction, if any.
     * An empty list means no pages changed. In queue mode a rebuild is dispatched after commit.
     *
     * @param  list<string>  $pages
     */
    public static function record(array $pages, ?string $connection = null): void
    {
        if ($pages !== []) {
            self::request($pages, $connection, full: false);
        }
    }

    public static function requestFullRebuild(): void
    {
        self::request([], null, full: true);
    }

    /** @param list<string> $pages */
    private static function request(array $pages, ?string $connection, bool $full): void
    {
        $database = DB::connection($connection);
        $queued = GenerationMode::fromConfiguration() === GenerationMode::Queue;

        if ($database->getName() !== DB::getDefaultConnection()) {
            throw new LogicException('Sitemap changes must use the default database connection.');
        }

        $database->transaction(function () use ($pages, $database, $full, $queued): void {
            foreach (array_unique($pages) as $page) {
                PageModification::record($page, $database->getName());
            }

            SitemapRebuild::recordRequest($database->getName(), $full);

            if ($queued) {
                $database->afterCommit(static fn () => GenerateSitemap::dispatch());
            }
        });
    }
}
