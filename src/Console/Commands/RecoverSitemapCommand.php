<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use Throwable;

class RecoverSitemapCommand extends Command
{
    protected $signature = 'sitemap:recover';

    protected $description = 'Rebuild the sitemap when it is missing or has pending changes, and remove abandoned cache entries.';

    public function handle(SitemapSnapshotCache $snapshotCache, SitemapGenerator $generator): int
    {
        try {
            $generator->compactChanges();
        } catch (Throwable $exception) {
            // Compaction only keeps page-version reads cheap; recovery does not depend on it.
            report($exception);
        }

        $pending = SitemapChange::hasPending();
        $hasPublication = $snapshotCache->reconcile();

        try {
            $snapshotCache->pruneAbandonedPublications();
        } catch (Throwable $exception) {
            // Leftover cache entries never affect serving, so recovery continues.
            report($exception);
        }

        if (! $pending && $hasPublication) {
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
