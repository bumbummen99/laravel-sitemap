<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class RecoverSitemapCommand extends Command
{
    protected $signature = 'sitemap:recover';

    protected $description = 'Rebuild the sitemap when it is missing or has pending changes.';

    public function handle(SitemapSnapshotCache $snapshotCache, SitemapGenerator $generator): int
    {
        if (GenerationMode::fromConfiguration() === GenerationMode::Request) {
            $generator->generateIfStale();

            return self::SUCCESS;
        }

        $pending = SitemapRebuild::hasPendingRequest();
        $publication = $snapshotCache->cached() ?? $snapshotCache->restore();

        if ($pending || $publication === null) {
            GenerateSitemap::dispatch();
        }

        return self::SUCCESS;
    }
}
