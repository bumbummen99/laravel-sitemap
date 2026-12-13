<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class RecoverSitemapCommand extends Command
{
    protected $signature = 'sitemap:recover';

    protected $description = 'Point readers at the published sitemap again, and rebuild it when it is missing or has pending changes.';

    public function handle(SitemapSnapshotCache $snapshotCache, SitemapGenerator $generator): int
    {
        $pending = SitemapChange::hasPending();
        $published = $snapshotCache->reconcile();

        if (! $pending && $published !== null) {
            return self::SUCCESS;
        }

        if (GenerationMode::fromConfiguration() === GenerationMode::Request) {
            $generator->tryGenerate();
        } else {
            GenerateSitemap::dispatch();
        }

        return self::SUCCESS;
    }
}
