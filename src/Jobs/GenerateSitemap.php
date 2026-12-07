<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use SkyRaptor\LaravelSitemap\DeploymentTimestamp;
use SkyRaptor\LaravelSitemap\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use Spatie\Sitemap\Sitemap;

class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const string CACHE_KEY = 'sitemap.xml';

    public int $uniqueFor = 300;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 15;

    public function handle(): void
    {
        $cache = Cache::store(config('laravel-sitemap.cache_store'));
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        $store->lock('sitemap:generate', 120)->block(1, function () use ($cache): void {
            $version = SitemapRebuild::query()->useWritePdo()->whereKey(1)->value('requested_version') ?? 0;
            $sitemap = Sitemap::create();
            $deployment = DeploymentTimestamp::get();

            foreach (app(LaravelSitemap::class)->entries() as $entry) {
                $sitemap->add($entry->toUrl($deployment));
            }

            if (! $cache->forever(self::CACHE_KEY, $sitemap->render())) {
                throw new RuntimeException('Failed to cache the sitemap.');
            }

            SitemapRebuild::query()->whereKey(1)->where('requested_version', $version)
                ->update(['completed_version' => $version]);
        });
    }
}
