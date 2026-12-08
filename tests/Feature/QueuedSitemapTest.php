<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Observers\SitemapObserver;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Support\PageCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use Spatie\Sitemap\Tags\Url;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'laravel-sitemap.cache_store' => 'array',
        'laravel-sitemap.entries' => [SitemapTestEntry::class],
    ]);

    (require __DIR__.'/../../database/migrations/2026_01_01_000000_create_sitemap_tables.php')->up();
    (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_sitemap_entry_results.php')->up();
    Schema::create('sitemap_test_models', function (Blueprint $table): void {
        $table->id();
        $table->boolean('published')->default(true);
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
    /** @var array<string, string> $sitemaps */
    $sitemaps = Cache::store('array')->get(GenerateSitemap::CACHE_KEY);
    expect($sitemaps['sitemap.xml'])->toContain('https://example.test/test', '2026-01-02T10:00:00');
    $this->assertDatabaseHas('sitemap_rebuilds', ['id' => 1, 'requested_version' => 1, 'completed_version' => 1]);
});

it('refreshes entries with numeric modification page names', function (string $page): void {
    Queue::fake([GenerateSitemap::class]);
    $entry = match ($page) {
        '0' => new class extends SitemapTestEntry
        {
            public const ?string MODIFICATION_PAGE = '0';
        },
        '123' => new class extends SitemapTestEntry
        {
            public const ?string MODIFICATION_PAGE = '123';
        },
    };
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $this->travelTo(Carbon::parse('2026-01-02 UTC'));
    SitemapChanges::record([$page]);
    (new GenerateSitemap)->handle();

    $this->travelTo(Carbon::parse('2026-01-03 UTC'));
    SitemapChanges::record([$page]);
    (new GenerateSitemap)->handle();

    $this->get('/sitemap.xml')->assertOk()->assertSee('2026-01-03T00:00:00', false);
})->with(['0', '123']);

it('renders each matching model as an individual sitemap URL', function (): void {
    config([
        'laravel-sitemap.entries' => [SitemapPostsEntry::class],
        'laravel-sitemap.stylesheet_url' => 'https://example.test/sitemap.xsl',
    ]);
    $this->travelTo(Carbon::parse('2026-01-05 00:00:00 UTC'));

    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
        ['published' => false, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => null],
    ]);

    (new GenerateSitemap)->handle();

    /** @var array<string, string> $sitemaps */
    $sitemaps = Cache::store('array')->get(GenerateSitemap::CACHE_KEY);

    expect($sitemaps['sitemap.xml'])
        ->toContain('https://example.test/blog/1', 'https://example.test/blog/2')
        ->toContain('2026-01-02T00:00:00', '2026-01-03T00:00:00')
        ->toContain('https://example.test/blog/4', '2026-01-05T00:00:00')
        ->toContain('sitemap.xsl', 'fr.example.test/blog/1', 'images/1.jpg', 'videos/1.jpg');
    expect($sitemaps['sitemap.xml'])->toContain('<video:video>');
    expect($sitemaps['sitemap.xml'])->not->toContain('https://example.test/blog/3');
});

it('reads dynamic URLs from the primary database connection', function (): void {
    config([
        'database.connections.sitemap_read_write' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
            'read' => ['database' => ':memory:'],
            'write' => ['database' => ':memory:'],
            'sticky' => false,
        ],
    ]);
    DB::purge('sitemap_read_write');

    $connection = DB::connection('sitemap_read_write');
    $createTable = 'CREATE TABLE sitemap_test_models (id INTEGER PRIMARY KEY, name TEXT NOT NULL)';
    $connection->getReadPdo()->exec($createTable);
    $connection->getPdo()->exec($createTable);
    $connection->getReadPdo()->exec("INSERT INTO sitemap_test_models (id, name) VALUES (1, 'replica')");
    $connection->getPdo()->exec("INSERT INTO sitemap_test_models (id, name) VALUES (1, 'primary')");

    $model = new class extends Model
    {
        protected $connection = 'sitemap_read_write';

        protected $table = 'sitemap_test_models';

        public $timestamps = false;
    };
    $entry = new class($model) extends EloquentSitemapEntry
    {
        public const ?string MODIFICATION_PAGE = 'read-write';

        public function __construct(private Model $model) {}

        protected function query(): Builder
        {
            return $this->model->newQuery();
        }

        protected function getUrlForModel(Model $model): string
        {
            return 'https://example.test/'.$model->getAttribute('name');
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    (new GenerateSitemap)->handle();

    $xml = Cache::store('array')->get(GenerateSitemap::CACHE_KEY)['sitemap.xml'];
    expect($xml)->toContain('https://example.test/primary')
        ->not->toContain('https://example.test/replica');
});

it('restores a cold runtime cache from persisted results without querying models', function (): void {
    config(['laravel-sitemap.entries' => [SitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        'published' => true,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-02 00:00:00',
    ]);

    (new GenerateSitemap)->handle();
    $previousSitemap = Cache::store('array')->get(GenerateSitemap::CACHE_KEY)['sitemap.xml'];
    Cache::store('array')->forget(GenerateSitemap::CACHE_KEY);
    $modelQueries = 0;
    $snapshotResultsReadInTransaction = false;
    DB::listen(function ($query) use (&$modelQueries, &$snapshotResultsReadInTransaction): void {
        if (str_contains(strtolower($query->sql), 'sitemap_entry_results')) {
            $snapshotResultsReadInTransaction = DB::transactionLevel() > 0;
        }

        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && str_contains(strtolower($query->sql), 'sitemap_test_models')) {
            $modelQueries++;
        }
    });

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/blog/1', false);

    expect(Cache::store('array')->get(GenerateSitemap::CACHE_KEY)['sitemap.xml'])->toBe($previousSitemap)
        ->and($modelQueries)->toBe(0)
        ->and($snapshotResultsReadInTransaction)->toBeTrue();
});

it('restores a cold runtime cache during recovery without queuing a rebuild', function (): void {
    Queue::fake([GenerateSitemap::class]);
    (new GenerateSitemap)->handle();
    $previousSitemaps = Cache::store('array')->get(GenerateSitemap::CACHE_KEY);
    Cache::store('array')->forget(GenerateSitemap::CACHE_KEY);

    $this->artisan('sitemap:recover')->assertSuccessful();

    expect(Cache::store('array')->get(GenerateSitemap::CACHE_KEY))->toBe($previousSitemaps);
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('serves but does not cache a snapshot while generation holds the sitemap lock', function (): void {
    (new GenerateSitemap)->handle();
    Cache::store('array')->forget(GenerateSitemap::CACHE_KEY);
    $store = Cache::store('array')->getStore();

    if (! $store instanceof LockProvider) {
        throw new LogicException('The test cache store must support locks.');
    }

    $lock = $store->lock(
        GenerateSitemap::LOCK_KEY,
        GenerateSitemap::LOCK_TTL_SECONDS,
    );
    expect($lock->get())->toBeTrue();

    try {
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/test', false);
        expect(Cache::store('array')->has(GenerateSitemap::CACHE_KEY))->toBeFalse();
    } finally {
        $lock->release();
    }

    $latestSitemaps = ['sitemap.xml' => '<latest/>'];
    Cache::store('array')->forever(GenerateSitemap::CACHE_KEY, $latestSitemaps);

    expect(app(SitemapSnapshotCache::class)->restore())->toBe($latestSitemaps);
});

it('restores the original sitemap layout and stylesheet from a cold cache', function (): void {
    config([
        'laravel-sitemap.entries' => [SitemapPostsEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 2,
        'laravel-sitemap.stylesheet_url' => 'https://example.test/old-sitemap.xsl',
    ]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
    ]);

    (new GenerateSitemap)->handle();
    $previousSitemaps = Cache::store('array')->get(GenerateSitemap::CACHE_KEY);
    Cache::store('array')->forget(GenerateSitemap::CACHE_KEY);
    config([
        'laravel-sitemap.max_tags_per_sitemap' => 50000,
        'laravel-sitemap.stylesheet_url' => null,
    ]);

    $this->get('/sitemap.xml')->assertOk();

    expect(Cache::store('array')->get(GenerateSitemap::CACHE_KEY))->toBe($previousSitemaps);
});

it('recomputes only entries whose tracked page changed', function (): void {
    $staticEntry = new class extends SitemapEntry
    {
        public function getUrl(): string
        {
            return 'https://example.test/static';
        }
    };
    config(['laravel-sitemap.entries' => [SitemapPostsEntry::class, $staticEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        'published' => true,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-02 00:00:00',
    ]);

    (new GenerateSitemap)->handle();

    Queue::fake([GenerateSitemap::class]);
    SitemapTestModel::observe(SitemapObserver::class);
    $model = SitemapTestModel::query()->findOrFail(1);
    $model->published = false;
    $model->save();
    $modelQueries = 0;
    DB::listen(function ($query) use (&$modelQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && str_contains(strtolower($query->sql), 'sitemap_test_models')) {
            $modelQueries++;
        }
    });

    (new GenerateSitemap)->handle();

    $sitemap = Cache::store('array')->get(GenerateSitemap::CACHE_KEY)['sitemap.xml'];
    expect($modelQueries)->toBe(1)
        ->and($sitemap)->toContain('https://example.test/static')
        ->and($sitemap)->not->toContain('https://example.test/blog/1');
});

it('recomputes every entry when a full generation is requested', function (): void {
    config(['laravel-sitemap.entries' => [SitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        'published' => true,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-02 00:00:00',
    ]);

    (new GenerateSitemap)->handle();
    Queue::fake([GenerateSitemap::class]);
    SitemapChanges::record([]);
    $modelQueries = 0;
    DB::listen(function ($query) use (&$modelQueries): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'select')
            && str_contains(strtolower($query->sql), 'sitemap_test_models')) {
            $modelQueries++;
        }
    });

    (new GenerateSitemap)->handle();

    expect($modelQueries)->toBe(2);
    $this->assertDatabaseHas('sitemap_rebuilds', ['id' => 1, 'full_version' => 1]);
});

it('prunes persisted results when an entry is removed from configuration', function (): void {
    config(['laravel-sitemap.entries' => [SitemapTestEntry::class, SitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        'published' => true,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-02 00:00:00',
    ]);

    (new GenerateSitemap)->handle();

    expect(DB::table('sitemap_entry_results')->count())->toBe(2);

    config(['laravel-sitemap.entries' => [SitemapTestEntry::class]]);
    (new GenerateSitemap)->handle();

    expect(DB::table('sitemap_entry_results')->count())->toBe(1);
    $this->get('/sitemap.xml')->assertOk()->assertDontSee('https://example.test/blog/1', false);
});

it('allows entries to add Spatie URL tags', function (): void {
    $entry = new class extends SitemapTestEntry
    {
        protected function customizeUrl(Url $url, ?Model $model): Url
        {
            return $url->addImage('https://example.test/images/static.jpg');
        }
    };
    config(['laravel-sitemap.entries' => [$entry::class]]);

    (new GenerateSitemap)->handle();

    /** @var array<string, string> $sitemaps */
    $sitemaps = Cache::store('array')->get(GenerateSitemap::CACHE_KEY);
    expect($sitemaps['sitemap.xml'])->toContain('images/static.jpg');
});

it('allows dynamic entries to map models without Sitemapable', function (): void {
    $entry = new class extends SitemapPostsEntry
    {
        protected function getUrlForModel(Model $model): string
        {
            return 'https://example.test/custom/'.(string) $model->getKey();
        }
    };
    config(['laravel-sitemap.entries' => [$entry::class]]);
    SitemapTestModel::query()->create();

    (new GenerateSitemap)->handle();

    /** @var array<string, string> $sitemaps */
    $sitemaps = Cache::store('array')->get(GenerateSitemap::CACHE_KEY);
    expect($sitemaps['sitemap.xml'])->toContain('https://example.test/custom/1');
});

it('splits large sitemaps into cached files served through the sitemap routes', function (): void {
    config([
        'laravel-sitemap.entries' => [SitemapPostsEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 2,
        'laravel-sitemap.stylesheet_url' => 'https://example.test/sitemap.xsl',
    ]);
    Queue::fake([GenerateSitemap::class]);

    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-05 00:00:00'],
    ]);

    (new GenerateSitemap)->handle();

    $this->get('/sitemap.xml')->assertOk()->assertSee('sitemap_0.xml', false)
        ->assertSee('sitemap_1.xml', false);
    $this->get('/sitemap.xml')->assertSee('sitemap.xsl', false);
    $this->get('/sitemap_0.xml')->assertOk()->assertSee('sitemap.xsl', false)
        ->assertSee('https://example.test/blog/1', false)->assertSee('https://example.test/blog/2', false);
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/blog/3', false)
        ->assertSee('https://example.test/blog/4', false);
    $this->get('/sitemap_2.xml')->assertNotFound();

    $this->travelTo(Carbon::parse('2026-01-06 00:00:00 UTC'));
    DB::table('sitemap_test_models')->where('id', 3)->update(['published' => false]);
    SitemapChanges::record(['posts']);
    (new GenerateSitemap)->handle();
    $this->get('/sitemap.xml')->assertSee('2026-01-06T00:00:00', false);
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/blog/4', false);
});

it('updates a child sitemap lastmod when an earlier entry becomes empty', function (): void {
    config([
        'laravel-sitemap.max_tags_per_sitemap' => 2,
    ]);
    Queue::fake([GenerateSitemap::class]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
    ]);

    $firstEntry = new class extends SitemapPostsEntry
    {
        public const ?string MODIFICATION_PAGE = 'first';

        protected function query(): Builder
        {
            return SitemapTestModel::query()->whereKey(1)->where('published', true);
        }

        protected function getUrlForModel(Model $model): string
        {
            return 'https://example.test/first/'.(string) $model->getKey();
        }
    };
    $remainingEntry = new class extends SitemapPostsEntry
    {
        public const ?string MODIFICATION_PAGE = 'remaining';

        protected function query(): Builder
        {
            return SitemapTestModel::query()->whereIn('id', [2, 3, 4]);
        }

        protected function getUrlForModel(Model $model): string
        {
            return 'https://example.test/remaining/'.(string) $model->getKey();
        }
    };
    config(['laravel-sitemap.entries' => [$firstEntry::class, $remainingEntry::class]]);

    $this->travelTo(Carbon::parse('2026-01-02 00:00:00 UTC'));
    SitemapChanges::record(['first', 'remaining']);
    (new GenerateSitemap)->handle();

    $this->travelTo(Carbon::parse('2026-01-03 00:00:00 UTC'));
    DB::table('sitemap_test_models')->where('id', 1)->update(['published' => false]);
    SitemapChanges::record(['first']);
    (new GenerateSitemap)->handle();

    $this->get('/sitemap.xml')->assertOk()->assertSee('2026-01-03T00:00:00', false);
    $this->get('/sitemap_0.xml')->assertOk()
        ->assertSee('https://example.test/remaining/2', false)
        ->assertSee('https://example.test/remaining/3', false)
        ->assertSee('2026-01-01T00:00:00', false);
});

it('rejects a sitemap size limit outside the protocol maximum', function (): void {
    config(['laravel-sitemap.max_tags_per_sitemap' => 50001]);

    expect(fn () => app(SitemapRenderer::class)->render())
        ->toThrow(LogicException::class, 'between 1 and 50000');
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
