<?php

declare(strict_types=1);

use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\CallbackSitemapEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;

beforeEach(function (): void {
    config([
        'queue.default' => 'sync',
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
        'laravel-sitemap.generation' => 'auto',
        'laravel-sitemap.entries' => [SitemapTestEntry::class],
    ]);

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
    Queue::fake([GenerateSitemap::class]);
});

/** @return Closure(string): void Changes the URL the configured entry renders; 'fail' makes it throw. */
function useCallbackEntry(string $url): Closure
{
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url === 'fail' ? throw new RuntimeException('The entry failed.') : $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    return function (string $next) use (&$url): void {
        $url = $next;
    };
}

it('builds in the sitemap request instead of the saving request when the queue is sync', function (): void {
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/test', false);

    SitemapTestModel::query()->create();

    expect(SitemapRebuild::hasPendingRequest())->toBeTrue();
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/test', false);
    expect(SitemapRebuild::hasPendingRequest())->toBeFalse();
    Queue::assertNothingPushed();
});

it('keeps queueing rebuilds when the default queue is asynchronous', function (): void {
    config(['queue.default' => 'database']);

    SitemapChanges::record(['test']);

    Queue::assertPushed(GenerateSitemap::class);
});

it('rejects an unknown generation mode', function (): void {
    config(['laravel-sitemap.generation' => 'cron']);

    $this->artisan('sitemap:generate');
})->throws(LogicException::class, "The sitemap generation mode must be 'auto', 'queue', or 'request'.");

it('serves the last published sitemap while another build holds the lock', function (): void {
    $setUrl = useCallbackEntry('https://example.test/previous');
    $previous = $this->get('/sitemap.xml')->assertOk()->getContent();
    $setUrl('https://example.test/current');
    SitemapChanges::record(['callback']);

    $store = Cache::store('sitemap')->getStore();
    assert($store instanceof LockProvider);
    $lock = $store->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS);
    $lock->get();

    try {
        $this->get('/sitemap.xml')->assertOk()->assertContent($previous);
        expect(SitemapRebuild::hasPendingRequest())->toBeTrue();
    } finally {
        $lock->release();
    }

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
});

it('reports a failed build and serves the last published sitemap until a later request succeeds', function (): void {
    Exceptions::fake();
    $setUrl = useCallbackEntry('https://example.test/previous');
    $previous = $this->get('/sitemap.xml')->assertOk()->getContent();
    $setUrl('fail');
    SitemapChanges::record(['callback']);

    $this->get('/sitemap.xml')->assertOk()->assertContent($previous);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The entry failed.');
    expect(SitemapRebuild::hasPendingRequest())->toBeTrue();

    $setUrl('https://example.test/current');
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
});

it('repairs a failed post-commit publication on the next request without rerendering', function (): void {
    Exceptions::fake();
    $setUrl = useCallbackEntry('https://example.test/previous');
    $previous = $this->get('/sitemap.xml')->assertOk()->getContent();
    $setUrl('https://example.test/committed');
    SitemapChanges::record(['callback']);

    Event::listen(WritingKey::class, static function (WritingKey $event): void {
        if ($event->storeName === 'sitemap' && $event->key === SitemapSnapshotCache::CACHE_KEY) {
            throw new RuntimeException('The pointer write failed.');
        }
    });

    try {
        $this->get('/sitemap.xml')->assertOk()->assertContent($previous);
    } finally {
        Event::forget(WritingKey::class);
    }

    expect(SitemapRebuild::hasPendingRequest())->toBeFalse();
    $setUrl('fail');
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/committed', false);
    expect(app(SitemapSnapshotCache::class)->cached()?->files['sitemap.xml'])
        ->toContain('https://example.test/committed');
});

it('serves the cached sitemap if the database is unavailable in request mode', function (): void {
    Exceptions::fake();
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    Event::listen(QueryExecuted::class, static function (QueryExecuted $event): void {
        if (str_contains($event->sql, 'sitemap_rebuilds')) {
            throw new RuntimeException('The database is unavailable.');
        }
    });

    try {
        $this->get('/sitemap.xml')->assertOk()->assertContent($published);
    } finally {
        Event::forget(QueryExecuted::class);
    }

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The database is unavailable.');
});

it('builds directly from the generate and recover commands', function (): void {
    $setUrl = useCallbackEntry('https://example.test/previous');

    $this->artisan('sitemap:generate')->expectsOutput('Sitemap generated.')->assertSuccessful();
    expect(app(SitemapSnapshotCache::class)->cached()?->files['sitemap.xml'])
        ->toContain('https://example.test/previous');

    $setUrl('https://example.test/current');
    SitemapChanges::record(['callback']);
    $this->artisan('sitemap:recover')->assertSuccessful();

    expect(SitemapRebuild::hasPendingRequest())->toBeFalse()
        ->and(app(SitemapSnapshotCache::class)->cached()?->files['sitemap.xml'])
        ->toContain('https://example.test/current');
    Queue::assertNothingPushed();
});
