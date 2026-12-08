<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;

class RecoverSitemapCommand extends Command
{
    protected $signature = 'sitemap:recover';

    protected $description = 'Queue generation when the sitemap is missing or has pending changes.';

    public function handle(): int
    {
        $pending = SitemapRebuild::query()->useWritePdo()
            ->whereColumn('requested_version', '>', 'completed_version')->exists();
        $cache = Cache::store(config('laravel-sitemap.cache_store'));

        if (! $cache->has(GenerateSitemap::CACHE_KEY)) {
            $sitemaps = app(SitemapSnapshotCache::class)->restore();

            if ($sitemaps === null) {
                GenerateSitemap::dispatch();

                return self::SUCCESS;
            }
        }

        if ($pending) {
            GenerateSitemap::dispatch();
        }

        return self::SUCCESS;
    }
}
