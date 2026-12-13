<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\CallbackSitemapEntry;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
    ]);

    $this->loadSitemapMigrations();
    Queue::fake([GenerateSitemap::class]);

    $this->url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(fn (): string => $this->url);
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    $this->entry = $entry;
});

it('serves warm reads from the local copy with one small cache read and no database', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    $reads = [];
    Event::listen([CacheHit::class, CacheMissed::class], static function (CacheHit|CacheMissed $event) use (&$reads): void {
        $reads[] = $event->key;
    });
    $connection = DB::getDefaultConnection();
    DB::setDefaultConnection('unavailable');

    try {
        $this->get('/sitemap.xml')->assertOk()->assertContent($published);
        $this->get('/sitemap_0.xml')->assertNotFound();
    } finally {
        DB::setDefaultConnection($connection);
    }

    $pointerRead = [SitemapSnapshotCache::CACHE_KEY, SitemapSnapshotCache::CHANGE_KEY, SitemapSnapshotCache::REFLECTED_CHANGE_KEY];
    expect($reads)->toBe([...$pointerRead, ...$pointerRead])
        ->and(File::directories($this->localSitemapPath))->toHaveCount(1);
});

it('installs a new publication as soon as the cache pointer moves', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);

    $this->url = 'https://example.test/current';
    SitemapChanges::record([$this->entry->modificationPage()]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false)
        ->assertDontSee('https://example.test/previous', false);
});

it('uses the stored file hash for ETags instead of hashing local files per request', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $etag = $this->get('/sitemap.xml')->assertOk()->headers->get('ETag');
    $directory = File::directories($this->localSitemapPath)[0];
    $manifest = $directory.DIRECTORY_SEPARATOR.'.files.json';
    $xml = File::get($directory.DIRECTORY_SEPARATOR.'sitemap.xml');

    expect(json_decode(File::get($manifest), true))->toBe(['sitemap.xml' => hash('xxh128', $xml)])
        ->and($etag)->toBe('"'.hash('xxh128', $xml).'"');

    File::put($manifest, json_encode(['sitemap.xml' => str_repeat('a', 32)]));
    $this->get('/sitemap.xml')->assertOk()->assertHeader('ETag', '"'.str_repeat('a', 32).'"');

    // Copies installed by earlier versions list only file names, so their hash is computed.
    File::put($manifest, json_encode(['sitemap.xml']));
    $this->get('/sitemap.xml')->assertOk()->assertHeader('ETag', $etag);
    $this->get('/sitemap_0.xml')->assertNotFound();
});

it('keeps only the newest local publications', function (): void {
    foreach (['one', 'two', 'three'] as $build) {
        $this->url = "https://example.test/{$build}";
        SitemapChanges::record([$this->entry->modificationPage()]);
        Bus::dispatchNow(new GenerateSitemap);
        $this->get('/sitemap.xml')->assertOk()->assertSee($this->url, false);
    }

    expect(File::directories($this->localSitemapPath))->toHaveCount(2);
});

it('reads the stored file when the local copy is missing', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    File::deleteDirectory($this->localSitemapPath);

    $this->get('/sitemap.xml')->assertOk()->assertContent($published);

    expect(File::directories($this->localSitemapPath))->toHaveCount(1);
});

it('reads the stored file when a local publication file disappears', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    $publication = sitemapCacheStore()->get(SitemapSnapshotCache::CACHE_KEY);
    $localFile = $this->localSitemapPath.DIRECTORY_SEPARATOR.$publication.DIRECTORY_SEPARATOR.'sitemap.xml';

    File::delete($localFile);

    expect(File::isDirectory(dirname($localFile)))->toBeTrue();

    $this->get('/sitemap.xml')->assertOk()->assertContent($published);

    expect(File::exists($localFile))->toBeTrue();
});

it('serves the stored file and reports the failure when the local copy is unwritable', function (): void {
    Exceptions::fake();
    File::put($this->localSitemapPath, 'not a directory');
    Bus::dispatchNow(new GenerateSitemap);

    try {
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);
    } finally {
        File::delete($this->localSitemapPath);
    }

    Exceptions::assertReported(RuntimeException::class);
});

it('rejects an invalid local copy path', function (mixed $path): void {
    Bus::dispatchNow(new GenerateSitemap);
    config(['laravel-sitemap.local_copy_path' => $path]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/sitemap.xml'))->toThrow(LogicException::class);
})->with([
    'empty' => [''],
    'not a string' => [['storage']],
]);

it('never lets a cold read replace a newer publication', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    sitemapCacheStore()->flush();
    File::deleteDirectory($this->localSitemapPath);

    $this->url = 'https://example.test/current';
    SitemapChanges::record([$this->entry->modificationPage()]);
    $store = sitemapCacheStore();

    // Publish a newer build after the cold read loaded its files but before it repairs the pointer.
    $snapshotReads = 0;
    Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$snapshotReads, $store): void {
        if ($snapshotReads >= 2 || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'sitemap_snapshots')) {
            return;
        }

        if (++$snapshotReads === 2) {
            $store->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS)->forceRelease();
            Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());
        }
    });

    try {
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);
    } finally {
        Event::forget(QueryExecuted::class);
    }

    expect($snapshotReads)->toBe(2);
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
});
