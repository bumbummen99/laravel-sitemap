<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;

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
            $sitemaps = app(SitemapRenderer::class)->restoreSnapshot();

            if ($sitemaps === null) {
                GenerateSitemap::dispatch();

                return self::SUCCESS;
            }

            if (! $cache->forever(GenerateSitemap::CACHE_KEY, $sitemaps)) {
                throw new RuntimeException('Failed to restore the sitemap cache.');
            }
        }

        if ($pending) {
            GenerateSitemap::dispatch();
        }

        return self::SUCCESS;
    }
}
