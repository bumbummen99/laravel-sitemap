<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Observers\SitemapObserver;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Support\PageCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'laravel-sitemap.cache_store' => 'array',
        'laravel-sitemap.entries' => [SitemapTestEntry::class],
    ]);

    (require __DIR__.'/../../database/migrations/2026_01_01_000000_create_sitemap_tables.php')->up();
    Schema::create('sitemap_test_models', function (Blueprint $table): void {
        $table->id();
        $table->timestamps();
    });
});

it('serves the last sitemap or queues a build and returns 503 when missing', function (): void {
    Queue::fake([GenerateSitemap::class]);

    $this->get('/sitemap.xml')->assertStatus(503)->assertHeader('Retry-After', '60');
    Queue::assertPushed(GenerateSitemap::class);

    Cache::store('array')->forever('sitemap.xml', '<old/>');
    $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml')->assertSee('<old/>', false);
});

it('records changes transactionally and generates the pending sitemap', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $this->travelTo(Carbon::parse('2026-01-02 10:00:00 UTC'));

    SitemapChanges::record(['test']);

    Queue::assertPushed(GenerateSitemap::class);
    $this->assertDatabaseHas('sitemap_page_modifications', ['page' => 'test', 'last_modified_at' => '2026-01-02 10:00:00']);
    (new GenerateSitemap)->handle();
    expect(Cache::store('array')->get('sitemap.xml'))->toContain('https://example.test/test', '2026-01-02T10:00:00');
    $this->assertDatabaseHas('sitemap_rebuilds', ['id' => 1, 'requested_version' => 1, 'completed_version' => 1]);
});

it('does not record or dispatch a rolled back change', function (): void {
    Queue::fake([GenerateSitemap::class]);

    DB::beginTransaction();
    SitemapChanges::record(['test']);
    DB::rollBack();

    Queue::assertNotPushed(GenerateSitemap::class);
    $this->assertDatabaseMissing('sitemap_page_modifications', ['page' => 'test']);
    $this->assertDatabaseMissing('sitemap_rebuilds', ['id' => 1]);
});

it('recovers pending work even when a cached sitemap exists', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Cache::store('array')->forever('sitemap.xml', '<old/>');
    DB::table('sitemap_rebuilds')->insert(['id' => 1, 'requested_version' => 2, 'completed_version' => 1]);

    $this->artisan('sitemap:recover')->assertSuccessful();

    Queue::assertPushed(GenerateSitemap::class);
});

it('uses tracked model dates on cold start and recorded dates thereafter', function (): void {
    $this->travelTo(Carbon::parse('2026-01-02 10:00:00 UTC'));
    SitemapTestModel::query()->create();
    $entry = new SitemapTestEntry;
    $deployment = Carbon::parse('2026-01-01 10:00:00 UTC');

    expect($entry->getLastModificationDate($deployment)->toDateTimeString())->toBe('2026-01-02 10:00:00');
    DB::table('sitemap_page_modifications')->insert(['page' => 'test', 'last_modified_at' => '2026-01-03 10:00:00']);
    expect($entry->getLastModificationDate(Carbon::parse('2026-01-04 10:00:00 UTC'))->toDateTimeString())->toBe('2026-01-03 10:00:00');
});

it('tracks model saves and deletions atomically with the model', function (): void {
    SitemapTestModel::observe(SitemapObserver::class);
    Queue::fake([GenerateSitemap::class]);

    DB::beginTransaction();
    $model = SitemapTestModel::query()->create();
    DB::rollBack();

    Queue::assertNotPushed(GenerateSitemap::class);
    $this->assertDatabaseMissing('sitemap_test_models', ['id' => $model->id]);
    $this->assertDatabaseMissing('sitemap_page_modifications', ['page' => 'test']);

    $model = SitemapTestModel::query()->create();
    $model->delete();

    Queue::assertPushed(GenerateSitemap::class);
    $this->assertDatabaseHas('sitemap_page_modifications', ['page' => 'test', 'cache_version' => 2]);
});

it('makes a late stale page cache write inaccessible after a change', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $oldKey = PageCache::key('test', 'page');

    SitemapChanges::record(['test']);
    Cache::tags(['pages'])->put($oldKey, 'stale', 60);

    expect(PageCache::remember('test', 'page', ['pages'], fn () => 'fresh'))->toBe('fresh');
    Queue::assertPushed(GenerateSitemap::class);
});

it('keeps a concurrent change pending when a generation finishes', function (): void {
    Queue::fake([GenerateSitemap::class]);
    SitemapChanges::record(['test']);
    $recorded = false;
    DB::listen(function ($query) use (&$recorded): void {
        if (! $recorded && str_contains($query->sql, 'sitemap_page_modifications')) {
            $recorded = true;
            SitemapChanges::record(['test']);
        }
    });

    (new GenerateSitemap)->handle();

    $this->assertDatabaseHas('sitemap_rebuilds', ['id' => 1, 'requested_version' => 2, 'completed_version' => 0]);
    Queue::assertPushed(GenerateSitemap::class);
});

it('uses a custom model query on cold start and allows deployment opt-in', function (): void {
    DB::table('sitemap_test_models')->insert([
        ['created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
        ['created_at' => '2026-01-04 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
    ]);
    $entry = new class extends SitemapTestEntry
    {
        public const bool UPDATED_ON_DEPLOYMENT = true;

        /** @return list<Builder<SitemapTestModel>> */
        protected function trackedModelQueries(): array
        {
            return [SitemapTestModel::query()->where('id', 1)];
        }
    };

    expect($entry->getLastModificationDate(Carbon::parse('2026-01-01 UTC'))->toDateTimeString())->toBe('2026-01-02 00:00:00');
    DB::table('sitemap_page_modifications')->insert(['page' => 'test', 'last_modified_at' => '2026-01-03 00:00:00']);
    expect($entry->getLastModificationDate(Carbon::parse('2026-01-05 UTC'))->toDateTimeString())->toBe('2026-01-05 00:00:00');
});

it('does not queue recovery when a cached sitemap is current', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Cache::store('array')->forever('sitemap.xml', '<current/>');
    DB::table('sitemap_rebuilds')->insert(['id' => 1, 'requested_version' => 2, 'completed_version' => 2]);

    $this->artisan('sitemap:recover')->assertSuccessful();

    Queue::assertNotPushed(GenerateSitemap::class);
});

it('records a durable rebuild when generation is requested', function (): void {
    Queue::fake([GenerateSitemap::class]);

    $this->artisan('sitemap:generate')->assertSuccessful();

    $this->assertDatabaseHas('sitemap_rebuilds', ['id' => 1, 'requested_version' => 1, 'completed_version' => 0]);
    Queue::assertPushed(GenerateSitemap::class);
});

it('records only pages referencing a changed media item', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $entry = new class extends SitemapTestEntry
    {
        public function usesMedia(int|string $id): bool
        {
            return $id === 42;
        }
    };
    config(['laravel-sitemap.entries' => [$entry::class]]);

    app(LaravelSitemap::class)->mediaChanged(17);
    $this->assertDatabaseMissing('sitemap_page_modifications', ['page' => 'test']);
    Queue::assertNotPushed(GenerateSitemap::class);

    app(LaravelSitemap::class)->mediaChanged(42);
    $this->assertDatabaseHas('sitemap_page_modifications', ['page' => 'test']);
    Queue::assertPushed(GenerateSitemap::class);
});

it('rejects duplicate cold-start queries for the same model', function (): void {
    $entry = new class extends SitemapTestEntry
    {
        /** @return list<Builder<SitemapTestModel>> */
        protected function trackedModelQueries(): array
        {
            return [SitemapTestModel::query(), SitemapTestModel::query()];
        }
    };

    $entry->getLastModificationDate(Carbon::parse('2026-01-01 UTC'));
})->throws(LogicException::class, 'Invalid or duplicate sitemap query');
