<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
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

    expect($reads)->toBe([SitemapSnapshotCache::CACHE_KEY, SitemapSnapshotCache::CACHE_KEY])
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

it('falls back to the cached payload when the local copy is missing', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    File::deleteDirectory($this->localSitemapPath);

    $this->get('/sitemap.xml')->assertOk()->assertContent($published);

    expect(File::directories($this->localSitemapPath))->toHaveCount(1);
});

it('falls back to the cached payload when a local publication file disappears', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    $publication = Cache::store('sitemap')->get(SitemapSnapshotCache::CACHE_KEY);
    $localFile = $this->localSitemapPath.DIRECTORY_SEPARATOR.$publication['publication_id'].DIRECTORY_SEPARATOR.'sitemap.xml';

    File::delete($localFile);

    expect(File::isDirectory(dirname($localFile)))->toBeTrue();

    $this->get('/sitemap.xml')->assertOk()->assertContent($published);

    expect(File::exists($localFile))->toBeTrue();
});

it('serves from the shared cache when the local copy is disabled or unwritable', function (bool $enabled): void {
    Exceptions::fake();
    File::put($this->localSitemapPath, 'not a directory');
    config(['laravel-sitemap.local_copy.enabled' => $enabled]);
    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);

    if ($enabled) {
        Exceptions::assertReported(RuntimeException::class);
    } else {
        Exceptions::assertNothingReported();
    }

    File::delete($this->localSitemapPath);
})->with([
    'disabled' => [false],
    'unwritable' => [true],
]);

it('rejects an invalid local copy configuration', function (array $localCopy): void {
    Bus::dispatchNow(new GenerateSitemap);
    config(['laravel-sitemap.local_copy' => $localCopy]);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/sitemap.xml'))->toThrow(LogicException::class);
})->with([
    'missing switch' => [[]],
    'empty path' => [['enabled' => true, 'path' => '']],
]);

it('never lets a cold read replace a newer publication', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    Cache::store('sitemap')->flush();

    $this->url = 'https://example.test/current';
    SitemapChanges::record([$this->entry->modificationPage()]);
    $store = Cache::store('sitemap')->getStore();
    assert($store instanceof LockProvider);

    // Publish a newer build between restoring the snapshot and switching the cache pointer.
    $published = false;
    Event::listen(WritingKey::class, static function (WritingKey $event) use (&$published, $store): void {
        if ($published || ! str_starts_with($event->key, 'sitemap:publication:')) {
            return;
        }

        $published = true;
        $store->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS)->forceRelease();
        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());
    });

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);
    Event::forget(WritingKey::class);

    expect($published)->toBeTrue();
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
});
