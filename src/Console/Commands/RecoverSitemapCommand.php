<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;

class RecoverSitemapCommand extends Command
{
    protected $signature = 'sitemap:recover';

    protected $description = 'Queue generation when the sitemap is missing or has pending changes.';

    public function handle(): int
    {
        if (SitemapRebuild::query()->useWritePdo()->whereColumn('requested_version', '>', 'completed_version')->exists()
            || ! Cache::store(config('laravel-sitemap.cache_store'))->has(GenerateSitemap::CACHE_KEY)) {
            GenerateSitemap::dispatch();
        }

        return self::SUCCESS;
    }
}
