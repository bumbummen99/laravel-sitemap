<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;

class SitemapChanges
{
    /**
     * Record page revisions and a durable rebuild request in the caller's transaction, if any.
     * An empty page list requests a full rebuild.
     *
     * @param  list<string>  $pages
     */
    public static function record(array $pages, ?string $connection = null): void
    {
        $database = DB::connection($connection);

        if ($database->getName() !== DB::getDefaultConnection()) {
            throw new LogicException('Sitemap changes must use the default database connection.');
        }

        $database->transaction(function () use ($pages, $database): void {
            foreach (array_unique($pages) as $page) {
                PageModification::record($page, $database->getName());
            }

            SitemapRebuild::on($database->getName())->upsert(
                [['id' => 1, 'requested_version' => 0, 'completed_version' => 0, 'full_version' => 0]],
                ['id'],
                ['id'],
            );
            SitemapRebuild::on($database->getName())->whereKey(1)->increment('requested_version');

            if ($pages === []) {
                SitemapRebuild::on($database->getName())->whereKey(1)->increment('full_version');
            }

            $database->afterCommit(static fn () => GenerateSitemap::dispatch());
        });
    }
}
