<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class RecoverSitemapCommand extends Command
{
    protected $signature = 'sitemap:recover';

    protected $description = 'Queue generation when the sitemap is missing or has pending changes.';

    public function handle(SitemapSnapshotCache $snapshotCache): int
    {
        $pending = SitemapRebuild::hasPendingRequest();
        $hasPublication = $snapshotCache->hasCached() || $snapshotCache->restore() !== null;

        if ($pending || ! $hasPublication) {
            GenerateSitemap::dispatch();
        }

        return self::SUCCESS;
    }
}
