<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Storage;
use SkyRaptor\LaravelSitemap\Services\SitemapCacheStore;
use SkyRaptor\LaravelSitemap\Services\SitemapFiles;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;
use SkyRaptor\LaravelSitemap\Services\TemporarySitemapStream;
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

/**
 * The contents of the loaded files, by name.
 *
 * @return array<string, string>
 */
function sitemapXml(SitemapFiles $files): array
{
    return array_map(static fn (TemporarySitemapStream $stream): string => $stream->contents(), iterator_to_array($files->streams()));
}

/**
 * The contents of the published files in the database, by name.
 *
 * @return array<string, string>
 */
function publishedSitemapXml(): array
{
    $files = app(SitemapSnapshotStore::class)->publishedFiles()?->files;

    return $files === null ? [] : sitemapXml($files);
}

/**
 * The content hashes of the files stored on the sitemap disk.
 *
 * @return list<string>
 */
function storedSitemapFiles(): array
{
    $files = array_map(static fn (string $path): string => basename($path, '.xml'), Storage::disk(config('laravel-sitemap.disk'))->files('sitemap'));
    sort($files);

    return $files;
}
