<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use SkyRaptor\LaravelSitemap\Services\SitemapCacheStore;
use SkyRaptor\LaravelSitemap\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/** The configured sitemap cache store, which tests read, write, flush and lock directly. */
function sitemapCacheStore(): Store&LockProvider
{
    $store = app(SitemapCacheStore::class)->repository()->getStore();

    if (! $store instanceof LockProvider) {
        throw new LogicException('The sitemap cache store must support locks.');
    }

    return $store;
}
