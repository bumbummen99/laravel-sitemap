<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;
use SkyRaptor\LaravelSitemap\Enums\GenerationAttempt;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Jobs\RenderSitemapEntry;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\CachedPublications;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\PublicationId;
use SkyRaptor\LaravelSitemap\Services\SitemapChangeBatch;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapFiles;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;
use SkyRaptor\LaravelSitemap\Support\PageCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\CallbackSitemapEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use Spatie\Sitemap\Tags\Url;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
        'laravel-sitemap.entries' => [SitemapTestEntry::class],
    ]);

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
});

it('queues a build and returns 503 until the first sitemap is available', function (): void {
    Queue::fake([GenerateSitemap::class]);

    $this->get('/sitemap.xml')->assertStatus(503)->assertHeader('Retry-After', '60');
    Queue::assertPushed(GenerateSitemap::class);

    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap.xml')->assertOk()
        ->assertHeader('Content-Type', 'application/xml')->assertSee('https://example.test/test', false);
});

it('records changes transactionally and generates the pending sitemap', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $this->travelTo(Carbon::parse('2026-01-02 10:00:00 UTC'));

    DB::transaction(function (): void {
        SitemapChanges::record(['test']);
        Queue::assertNotPushed(GenerateSitemap::class);
    });

    Queue::assertPushed(GenerateSitemap::class);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap.xml')->assertOk()
        ->assertSee('https://example.test/test', false)->assertSee('2026-01-02T10:00:00', false);
});

it('debounces a burst of changes into one delayed build', function (int $debounce): void {
    Queue::fake([GenerateSitemap::class]);
    config(['laravel-sitemap.generation' => 'queue', 'laravel-sitemap.debounce' => $debounce]);

    SitemapChanges::record(['first']);
    SitemapChanges::record(['second']);
    SitemapChanges::requestFullRebuild();

    $job = Queue::pushed(GenerateSitemap::class)->sole();
    expect($job->delay)->toBe($debounce)
        ->and($job->uniqueFor())->toBeGreaterThan($debounce);
})->with([10, 0]);

it('skips a queued build while another build is running', function (): void {
    Exceptions::fake();
    Queue::fake([GenerateSitemap::class]);
    SitemapChanges::record(['test']);
    $lock = sitemapCacheStore()->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS);
    expect($lock->get())->toBeTrue();

    $job = (new GenerateSitemap)->withFakeQueueInteractions();
    $job->handle(app(SitemapGenerator::class), app(SitemapSnapshotCache::class));

    $job->assertNotReleased();
    Exceptions::assertNothingReported();
    expect(SitemapChange::hasPending())->toBeTrue();

    $lock->release();
    Bus::dispatchNow(new GenerateSitemap);
    expect(SitemapChange::hasPending())->toBeFalse();
});

it('does not republish a sitemap when a queued job has no pending work', function (): void {
    Queue::fake([GenerateSitemap::class]);

    Bus::dispatchNow(new GenerateSitemap);

    $revision = (int) DB::table('sitemap_snapshots')->value('revision');

    Bus::dispatchNow(new GenerateSitemap);

    expect(DB::table('sitemap_snapshots')->value('revision'))->toBe($revision)
        ->and(SitemapChange::hasPending())->toBeFalse();
});

it('rejects an invalid debounce', function (): void {
    config(['laravel-sitemap.generation' => 'queue', 'laravel-sitemap.debounce' => -1]);

    expect(fn () => SitemapChanges::record(['test']))
        ->toThrow(LogicException::class, 'The sitemap debounce must be a non-negative number of seconds.');
    expect(SitemapChange::hasPending())->toBeFalse();
});

it('does not request a rebuild when no pages have changed', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);

    SitemapChanges::record([]);
    Queue::assertNotPushed(GenerateSitemap::class);

    $this->artisan('sitemap:recover')->assertSuccessful();
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('refreshes entries with numeric modification page names', function (string $page): void {
    Queue::fake([GenerateSitemap::class]);
    $entry = new class($page) extends SitemapTestEntry
    {
        public function __construct(private readonly string $page) {}

        public function modificationPage(): ?string
        {
            return $this->page;
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $this->travelTo(Carbon::parse('2026-01-02 UTC'));
    SitemapChanges::record([$page]);
    Bus::dispatchNow(new GenerateSitemap);

    $this->travelTo(Carbon::parse('2026-01-03 UTC'));
    SitemapChanges::record([$page]);
    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()->assertSee('2026-01-03T00:00:00', false);
})->with(['0', '123']);

it('publishes and refreshes an entry that implements only the entry contract', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $this->travelTo(Carbon::parse('2026-01-05 UTC'));
    $entry = new class implements SitemapEntry
    {
        public string $location = 'https://example.test/custom';

        public function modificationPage(): ?string
        {
            return 'custom-source';
        }

        public function getLastModificationDate(): ?CarbonInterface
        {
            return now()->subDay();
        }

        public function urls(): iterable
        {
            yield Url::create($this->location)->setLastModificationDate(now()->subDays(2));
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $xml = new SimpleXMLElement($this->get('/sitemap.xml')->assertOk()->getContent());
    expect((string) $xml->url->loc)->toBe($entry->location)
        ->and(Carbon::parse((string) $xml->url->lastmod)->utc()->toDateString())->toBe('2026-01-03');

    $entry->location = 'https://example.test/updated';
    SitemapChanges::record(['custom-source']);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap.xml')->assertOk()
        ->assertSee($entry->location, false)->assertDontSee('https://example.test/custom', false);
});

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

    Bus::dispatchNow(new GenerateSitemap);

    $response = $this->get('/sitemap.xml')->assertOk()->assertSee('sitemap.xsl', false);
    $xml = new SimpleXMLElement($response->getContent());
    $lastmodByUrl = [];
    $elementsByUrl = [];

    foreach ($xml->url as $url) {
        $location = (string) $url->loc;
        $lastmod = (string) $url->lastmod;
        $lastmodByUrl[$location] = $lastmod !== '' ? Carbon::parse($lastmod)->utc()->toDateTimeString() : null;
        $elementsByUrl[$location] = $url;
    }

    expect($lastmodByUrl)->toEqual([
        'https://example.test/blog/1' => '2026-01-02 00:00:00',
        'https://example.test/blog/2' => '2026-01-03 00:00:00',
        'https://example.test/blog/4' => null,
    ]);

    $firstUrl = $elementsByUrl['https://example.test/blog/1'];
    expect((string) $firstUrl->children('http://www.w3.org/1999/xhtml')->link->attributes()['href'])
        ->toBe('https://fr.example.test/blog/1')
        ->and((string) $firstUrl->children('http://www.google.com/schemas/sitemap-image/1.1')->image->loc)
        ->toBe('https://example.test/images/1.jpg')
        ->and((string) $firstUrl->children('http://www.google.com/schemas/sitemap-video/1.1')->video->thumbnail_loc)
        ->toBe('https://example.test/videos/1.jpg');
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
        public function __construct(private Model $model) {}

        public function modificationPage(): ?string
        {
            return 'read-write';
        }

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

    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()
        ->assertSee('https://example.test/primary', false)
        ->assertDontSee('https://example.test/replica', false);
});

it('restores the published sitemap even when the application model table is unavailable', function (): void {
    config(['laravel-sitemap.entries' => [SitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        'published' => true,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-02 00:00:00',
    ]);

    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/blog/1', false);

    sitemapCacheStore()->flush();
    Schema::drop('sitemap_test_models');

    $this->get('/sitemap.xml')->assertOk()->assertContent($published->getContent());
});

it('restores a coherent sitemap when another build commits during the read', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'sitemap-');

    if ($database === false) {
        throw new RuntimeException('Could not create a temporary sitemap database.');
    }

    $connection = [
        'driver' => 'sqlite',
        'database' => $database,
        'prefix' => '',
        'journal_mode' => 'wal',
    ];
    config([
        'database.connections.sitemap_reader' => $connection,
        'database.connections.sitemap_writer' => $connection,
    ]);

    $defaultConnection = DB::getDefaultConnection();

    try {
        $this->artisan('migrate', [
            '--database' => 'sitemap_reader',
            '--path' => __DIR__.'/../../database/migrations',
            '--realpath' => true,
        ])->assertSuccessful();
        DB::setDefaultConnection('sitemap_reader');
        DB::connection('sitemap_writer')->getPdo();

        Queue::fake([GenerateSitemap::class]);
        $url = 'https://example.test/previous';
        $entry = new CallbackSitemapEntry(function () use (&$url): string {
            return $url;
        });
        app()->instance($entry::class, $entry);
        config([
            'laravel-sitemap.entries' => [$entry::class],
            'laravel-sitemap.stylesheet_url' => 'https://example.test/previous.xsl',
        ]);

        Bus::dispatchNow(new GenerateSitemap);
        $previous = $this->get('/sitemap.xml')->assertOk()->getContent();
        $cache = sitemapCacheStore();
        $cache->forget(SitemapSnapshotCache::CACHE_KEY);

        $url = 'https://example.test/current';
        config(['laravel-sitemap.stylesheet_url' => 'https://example.test/current.xsl']);
        $this->artisan('sitemap:generate')->assertSuccessful();

        // Let the reader enter the cold-cache path while a writer owns the cache lock.
        $lock = $cache->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS);
        expect($lock->get())->toBeTrue();

        $writerCommitted = false;
        DB::listen(static function (QueryExecuted $query) use ($lock, &$writerCommitted): void {
            if ($writerCommitted || $query->connectionName !== 'sitemap_reader') {
                return;
            }

            $lock->release();
            DB::setDefaultConnection('sitemap_writer');
            Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());
            $writerCommitted = true;
        });

        $duringBuild = $this->get('/sitemap.xml')->assertOk()->getContent();
        expect($writerCommitted)->toBeTrue();

        DB::setDefaultConnection('sitemap_reader');
        $cache->forget(SitemapSnapshotCache::CACHE_KEY);
        $current = $this->get('/sitemap.xml')->assertOk()->assertSee($url, false)->assertSee('current.xsl', false)->getContent();
        expect($duringBuild)->toBeIn([$previous, $current]);
    } finally {
        DB::setDefaultConnection($defaultConnection);
        DB::purge('sitemap_reader');
        DB::purge('sitemap_writer');
        unlink($database);
    }
});

it('warms the runtime cache during recovery without queuing a rebuild', function (int|string|array|null $cached): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk();
    sitemapCacheStore()->forget(SitemapSnapshotCache::CACHE_KEY);

    if ($cached !== null) {
        sitemapCacheStore()->forever(SitemapSnapshotCache::CACHE_KEY, $cached);
    }

    $this->artisan('sitemap:recover')->assertSuccessful();

    $connection = DB::getDefaultConnection();
    DB::setDefaultConnection('unavailable');

    try {
        $this->get('/sitemap.xml')->assertOk()->assertContent($published->getContent());
    } finally {
        DB::setDefaultConnection($connection);
    }

    Queue::assertNotPushed(GenerateSitemap::class);
})->with([
    'cache miss' => [null],
    'invalid cached publication' => [42],
    'publication with a missing payload' => ['1-'.str_repeat('a', 32)],
    'publication of another revision' => ['2-'.str_repeat('a', 32)],
    'invalid cached root' => [['sitemap.xml' => ['invalid']]],
    'invalid cached child' => [['sitemap.xml' => '<outdated/>', 'sitemap_0.xml' => 42]],
]);

it('restores the committed snapshot during a rebuild before publishing the new one', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $readDuringBuild = false;
    $entry = new CallbackSitemapEntry(function () use (&$readDuringBuild): string {
        if (! $readDuringBuild) {
            return 'https://example.test/previous';
        }

        $readDuringBuild = false;
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);
        $pointer = new PublicationId(sitemapCacheStore()->get(SitemapSnapshotCache::CACHE_KEY));
        expect($pointer->revision)->toBe(1)
            ->and(app(CachedPublications::class)->read($pointer)['sitemap.xml'])
            ->toContain('https://example.test/previous');

        return 'https://example.test/current';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    sitemapCacheStore()->flush();

    SitemapChanges::record([$entry->modificationPage()]);
    $readDuringBuild = true;
    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false)
        ->assertDontSee('https://example.test/previous', false);
});

it('serves a publication made after a cache miss without loading the snapshot', function (bool $lockHeld): void {
    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:generate')->assertSuccessful();
    $store = sitemapCacheStore();
    $lock = $store->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS);

    Event::listen(CacheMissed::class, function (CacheMissed $miss) use ($lock, $lockHeld): void {
        if ($miss->storeName !== 'sitemap' || $miss->key !== SitemapSnapshotCache::CACHE_KEY) {
            return;
        }

        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        if ($lockHeld) {
            expect($lock->get())->toBeTrue();
        }

        Schema::drop('sitemap_snapshots');
    });

    $this->withoutExceptionHandling();

    try {
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/test', false);
    } finally {
        if ($lockHeld) {
            $lock->release();
        }
    }
})->with(['lock available' => [false], 'lock held' => [true]]);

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

    Bus::dispatchNow(new GenerateSitemap);
    $publishedIndex = $this->get('/sitemap.xml')->assertOk()->assertSee('sitemap_0.xml', false);
    $publishedChild = $this->get('/sitemap_0.xml')->assertOk()->assertSee('old-sitemap.xsl', false);
    sitemapCacheStore()->flush();
    config([
        'laravel-sitemap.max_tags_per_sitemap' => 50000,
        'laravel-sitemap.stylesheet_url' => null,
    ]);

    $this->get('/sitemap.xml')->assertOk()->assertContent($publishedIndex->getContent());
    $this->get('/sitemap_0.xml')->assertOk()->assertContent($publishedChild->getContent());
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/blog/3', false);
});

it('keeps the previous publication and pending rebuild when XML assembly fails', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->assertSee($url, false)->getContent();

    $url = 'https://example.test/updated';
    config([
        'laravel-sitemap.entries' => [$entry::class, SitemapTestEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 1,
        'laravel-sitemap.stylesheet_url' => 'https://example.test/new.xsl',
    ]);
    SitemapChanges::record([$entry->modificationPage()]);

    $failIndexRendering = true;
    View::composer('laravel-sitemap::sitemapindex', static function () use (&$failIndexRendering): void {
        if ($failIndexRendering) {
            throw new RuntimeException('Sitemap index template failed.');
        }
    });

    try {
        expect(fn () => Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole()))
            ->toThrow(RuntimeException::class, 'Sitemap index template failed.');
    } finally {
        $failIndexRendering = false;
    }

    $this->get('/sitemap.xml')->assertOk()->assertContent($published);

    Queue::fake([GenerateSitemap::class]);
    sitemapCacheStore()->forget(SitemapSnapshotCache::CACHE_KEY);
    $this->get('/sitemap.xml')->assertOk()->assertContent($published);
    Queue::assertPushed(GenerateSitemap::class);

    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap.xml')->assertOk()->assertSee('sitemap_0.xml', false)->assertSee('new.xsl', false);
    $this->get('/sitemap_0.xml')->assertOk()->assertSee($url, false);
});

it('retries every entry after a full rebuild fails during assembly', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $renders = 0;
    $entry = new CallbackSitemapEntry(function () use (&$renders): string {
        $renders++;

        return 'https://example.test/entry';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);

    config([
        'laravel-sitemap.entries' => [$entry::class, SitemapTestEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 1,
    ]);
    $this->artisan('sitemap:generate')->assertSuccessful();

    $failIndexRendering = true;
    View::composer('laravel-sitemap::sitemapindex', static function () use (&$failIndexRendering): void {
        if ($failIndexRendering) {
            throw new RuntimeException('Sitemap index template failed.');
        }
    });

    try {
        expect(fn () => Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole()))
            ->toThrow(RuntimeException::class, 'Sitemap index template failed.');
    } finally {
        $failIndexRendering = false;
    }

    expect(DB::table('sitemap_snapshots')->value('revision'))->toBe(1)
        ->and($renders)->toBe(2);

    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    // The entries rendered in parallel were staged before assembly failed, so the retry reuses them.
    expect(DB::table('sitemap_snapshots')->value('revision'))->toBe(2)
        ->and($renders)->toBe(2)
        ->and(DB::table('sitemap_builds')->exists())->toBeFalse();
});

it('serves the stored sitemap on a cold read when the cache rejects it', function (): void {
    Exceptions::fake();
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    sitemapCacheStore()->flush();

    Event::listen(WritingKey::class, static function (WritingKey $event): void {
        if ($event->storeName === 'sitemap' && $event->key !== SitemapSnapshotCache::CACHE_KEY) {
            throw new RuntimeException('The item is too large for the cache.');
        }
    });

    try {
        $this->get('/sitemap.xml')->assertOk()->assertContent($published);
    } finally {
        Event::forget(WritingKey::class);
    }

    Exceptions::assertReported(RuntimeException::class);
});

it('recovers a failed cache publication using the committed entry results', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $previous = $this->get('/sitemap.xml')->assertOk()->getContent();
    $url = 'https://example.test/current';
    SitemapChanges::record([$entry->modificationPage()]);

    Event::listen(WritingKey::class, static function (WritingKey $event): void {
        if ($event->storeName === 'sitemap' && $event->key === SitemapSnapshotCache::CACHE_KEY) {
            throw new RuntimeException('Sitemap cache is unavailable.');
        }
    });

    expect(fn () => Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole()))
        ->toThrow(RuntimeException::class, 'Sitemap cache is unavailable.');
    Event::forget(WritingKey::class);

    $this->get('/sitemap.xml')->assertOk()->assertContent($previous);

    $url = 'https://example.test/unrecorded';
    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();
    $this->get('/sitemap.xml')->assertOk()
        ->assertSee('https://example.test/current', false)->assertDontSee($url, false);

    Queue::assertNotPushed(GenerateSitemap::class);
});

it('republishes a committed sitemap when the job retries after a failed cache publication', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $this->get('/sitemap.xml')->assertOk();
    $url = 'https://example.test/current';
    SitemapChanges::record([$entry->modificationPage()]);
    $job = Queue::pushed(GenerateSitemap::class)->sole();

    Event::listen(WritingKey::class, static function (WritingKey $event): void {
        if ($event->storeName === 'sitemap' && $event->key === SitemapSnapshotCache::CACHE_KEY) {
            throw new RuntimeException('Sitemap cache is unavailable.');
        }
    });

    expect(fn () => Bus::dispatchNow($job))->toThrow(RuntimeException::class, 'Sitemap cache is unavailable.');
    Event::forget(WritingKey::class);
    $revision = DB::table('sitemap_snapshots')->value('revision');

    Bus::dispatchNow($job);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
    expect(DB::table('sitemap_snapshots')->value('revision'))->toBe($revision);
});

it('dates child sitemaps by their last change and omits URL lastmod until an entry knows it', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $entry = new CallbackSitemapEntry(fn (): string => 'https://example.test/callback');
    app()->instance($entry::class, $entry);
    config([
        'laravel-sitemap.entries' => [$entry::class, SitemapTestEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 1,
    ]);
    $this->travelTo(Carbon::parse('2026-01-02 UTC'));

    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap_0.xml')->assertOk()->assertSee('https://example.test/callback', false)->assertDontSee('<lastmod>', false);
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/test', false)->assertDontSee('<lastmod>', false);

    $this->travelTo(Carbon::parse('2026-01-03 UTC'));
    SitemapChanges::record([$entry->modificationPage()]);
    Bus::dispatchNow(new GenerateSitemap);

    $index = new SimpleXMLElement($this->get('/sitemap.xml')->assertOk()->getContent());
    $callback = new SimpleXMLElement($this->get('/sitemap_0.xml')->assertOk()->getContent());
    expect((string) $index->sitemap[0]->lastmod)->toBe('2026-01-03T00:00:00+00:00')
        ->and((string) $index->sitemap[1]->lastmod)->toBe('2026-01-02T00:00:00+00:00')
        ->and((string) $callback->url->lastmod)->toBe('2026-01-03T00:00:00+00:00');
    $this->get('/sitemap_1.xml')->assertOk()->assertDontSee('<lastmod>', false);
});

it('replaces an outdated publication left by a cache swap during recovery', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    $cache = sitemapCacheStore();

    Bus::dispatchNow(new GenerateSitemap);
    $previousPointer = $cache->get(SitemapSnapshotCache::CACHE_KEY);
    $previousPayloadKey = 'sitemap:publication:'.$previousPointer;
    $previousPayload = $cache->get($previousPayloadKey);
    $previousChunks = [];
    foreach ($previousPayload['files'] as $metadata) {
        for ($index = 0; $index < $metadata['chunks']; $index++) {
            $key = 'sitemap:file:'.$metadata['hash'].':'.$index;
            $previousChunks[$key] = $cache->get($key);
        }
    }

    $url = 'https://example.test/current';
    SitemapChanges::record([$entry->modificationPage()]);
    Bus::dispatchNow(new GenerateSitemap);

    // The replacement endpoint still holds the cache contents of an earlier publication.
    $cache->flush();
    $cache->forever(SitemapSnapshotCache::CACHE_KEY, $previousPointer);
    $cache->forever($previousPayloadKey, $previousPayload);
    foreach ($previousChunks as $key => $data) {
        $cache->forever($key, $data);
    }
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);

    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();

    $this->get('/sitemap.xml')->assertOk()
        ->assertSee('https://example.test/current', false)
        ->assertDontSee('https://example.test/previous', false);
    expect($cache->get($previousPayloadKey))->toBeNull();
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('refreshes entries according to the rebuild requested', function (bool $fullBuild): void {
    Queue::fake([GenerateSitemap::class]);
    $changedUrl = 'https://example.test/original';
    $otherUrl = 'https://example.test/other-original';
    $otherWasRead = false;
    $changed = new CallbackSitemapEntry(function () use (&$changedUrl): string {
        return $changedUrl;
    });
    $other = new class(function () use (&$otherUrl, &$otherWasRead): string {
        $otherWasRead = true;

        return $otherUrl;
    }) extends CallbackSitemapEntry
    {
        public function modificationPage(): ?string
        {
            return 'other';
        }
    };
    app()->instance($changed::class, $changed);
    app()->instance($other::class, $other);
    config(['laravel-sitemap.entries' => [$changed::class, $other::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $changedUrl = 'https://example.test/updated';
    $otherUrl = 'https://example.test/other-updated';
    $otherWasRead = false;

    if ($fullBuild) {
        $this->artisan('sitemap:generate')->assertSuccessful();
    } else {
        SitemapChanges::record([$changed->modificationPage()]);
    }

    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    expect($otherWasRead)->toBe($fullBuild);
    $response = $this->get('/sitemap.xml')->assertOk()
        ->assertSee($changedUrl, false)->assertDontSee('https://example.test/original', false);

    if ($fullBuild) {
        $response->assertSee($otherUrl, false)->assertDontSee('https://example.test/other-original', false);
    } else {
        $response->assertSee('https://example.test/other-original', false)->assertDontSee($otherUrl, false);
    }
})->with(['incremental rebuild' => [false], 'forced full rebuild' => [true]]);

it('removes the stored URLs of an entry removed from configuration', function (): void {
    config(['laravel-sitemap.entries' => [SitemapTestEntry::class, SitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        'published' => true,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-02 00:00:00',
    ]);

    Bus::dispatchNow(new GenerateSitemap);

    expect(DB::table('sitemap_urls')->distinct()->count('entry_key'))->toBe(2);

    config(['laravel-sitemap.entries' => [SitemapTestEntry::class]]);
    SitemapChanges::requestFullRebuild();
    Bus::dispatchNow(new GenerateSitemap);

    expect(DB::table('sitemap_urls')->distinct()->count('entry_key'))->toBe(1);
    $this->get('/sitemap.xml')->assertOk()->assertDontSee('https://example.test/blog/1', false);
});

it('allows dynamic entries to map models without Sitemapable', function (): void {
    $entry = new class extends EloquentSitemapEntry
    {
        protected function query(): Builder
        {
            return (new class extends Model
            {
                protected $table = 'sitemap_test_models';
            })->newQuery();
        }

        protected function getUrlForModel(Model $model): string
        {
            return 'https://example.test/custom/'.(string) $model->getKey();
        }
    };
    config(['laravel-sitemap.entries' => [$entry::class]]);
    SitemapTestModel::query()->create();

    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/custom/1', false);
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

    Bus::dispatchNow(new GenerateSitemap);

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
    Bus::dispatchNow(new GenerateSitemap);
    $this->get('/sitemap.xml')->assertSee('2026-01-06T00:00:00', false);
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/blog/4', false);
});

it('re-assembles only the child sitemap whose URLs an emptied entry removed', function (): void {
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
        public function modificationPage(): ?string
        {
            return 'first';
        }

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
        public function modificationPage(): ?string
        {
            return 'remaining';
        }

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
    Bus::dispatchNow(new GenerateSitemap);

    $this->travelTo(Carbon::parse('2026-01-03 00:00:00 UTC'));
    DB::table('sitemap_test_models')->where('id', 1)->update(['published' => false]);
    SitemapChanges::record(['first']);
    Bus::dispatchNow(new GenerateSitemap);

    $index = new SimpleXMLElement($this->get('/sitemap.xml')->assertOk()->getContent());
    $childDates = [];

    foreach ($index->sitemap as $child) {
        $lastmod = (string) $child->lastmod;
        $childDates[parse_url((string) $child->loc, PHP_URL_PATH)] = $lastmod !== ''
            ? Carbon::parse($lastmod)->utc()->toDateTimeString()
            : null;
    }

    expect($childDates)->toEqual([
        '/sitemap_0.xml' => '2026-01-03 00:00:00',
        '/sitemap_1.xml' => '2026-01-02 00:00:00',
    ]);

    $child = new SimpleXMLElement($this->get('/sitemap_0.xml')->assertOk()->getContent());
    $locations = [];

    foreach ($child->url as $url) {
        $locations[] = (string) $url->loc;
        $lastmod = (string) $url->lastmod;
        expect($lastmod !== '' ? Carbon::parse($lastmod)->utc()->toDateTimeString() : null)
            ->toBe('2026-01-01 00:00:00');
    }

    // The other URLs keep their child sitemaps, so crawlers need not fetch sitemap_1.xml again.
    expect($locations)->toBe(['https://example.test/remaining/2']);
    $this->get('/sitemap_1.xml')->assertOk()
        ->assertSee('https://example.test/remaining/3', false)->assertSee('https://example.test/remaining/4', false);
});

it('does not invalidate the page cache or queue a build for a rolled back change', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);
    PageCache::remember('test', 'page', ['pages'], fn () => 'before');

    DB::beginTransaction();

    try {
        SitemapChanges::record(['test']);
    } finally {
        DB::rollBack();
    }

    expect(PageCache::remember('test', 'page', ['pages'], fn () => 'after'))->toBe('before');
    $this->artisan('sitemap:recover')->assertSuccessful();
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('recovers pending work even when a cached sitemap exists', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);
    SitemapChanges::record(['test']);

    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();

    Queue::assertPushed(GenerateSitemap::class);
});

it('uses tracked model dates on cold start and recorded dates thereafter', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $this->travelTo(Carbon::parse('2026-01-02 10:00:00 UTC'));
    SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create());
    $entry = new SitemapTestEntry;
    $deployment = Carbon::parse('2026-01-01 10:00:00 UTC');

    expect($entry->getLastModificationDate($deployment)->toDateTimeString())->toBe('2026-01-02 10:00:00');
    $this->travelTo(Carbon::parse('2026-01-03 10:00:00 UTC'));
    SitemapChanges::record([$entry->modificationPage()]);

    expect($entry->getLastModificationDate(Carbon::parse('2026-01-04 10:00:00 UTC'))->toDateTimeString())->toBe('2026-01-03 10:00:00');
});

it('allows a caller to roll back an observed model save', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);
    PageCache::remember('test', 'page', ['pages'], fn () => 'before');

    DB::beginTransaction();

    try {
        $model = SitemapTestModel::query()->create();
    } finally {
        DB::rollBack();
    }

    expect(SitemapTestModel::query()->whereKey($model->getKey())->exists())->toBeFalse()
        ->and(PageCache::remember('test', 'page', ['pages'], fn () => 'after'))->toBe('before');
    $this->artisan('sitemap:recover')->assertSuccessful();
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('makes a late stale page cache write inaccessible after a change', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $inFlight = PageCache::remember('test', 'page', ['pages'], function (): string {
        SitemapChanges::record(['test']);

        return 'stale';
    });
    expect($inFlight)->toBe('stale')
        ->and(PageCache::remember('test', 'page', ['pages'], fn () => 'fresh'))->toBe('fresh');
    Queue::assertPushed(GenerateSitemap::class);
});

it('keeps cached values for different pages separate even when revisions match', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $rememberTitle = fn (string $page, string $title): string => PageCache::remember(
        $page, 'title', ['pages'], fn (): string => $title,
    );

    expect($rememberTitle('blog', 'Blog'))->toBe('Blog')
        ->and($rememberTitle('news', 'News'))->toBe('News');

    SitemapChanges::record(['blog']);

    expect($rememberTitle('blog', 'Blog updated'))->toBe('Blog updated')
        ->and($rememberTitle('news', 'Uncached news'))->toBe('News');
});

it('publishes a build and keeps a concurrent change pending for the next one', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $changeDuringBuild = false;
    $entry = new CallbackSitemapEntry(function () use (&$changeDuringBuild): string {
        if ($changeDuringBuild) {
            $changeDuringBuild = false;
            SitemapChanges::record(['callback']);

            return 'https://example.test/previous';
        }

        return 'https://example.test/current';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    $changeDuringBuild = true;
    SitemapChanges::record([$entry->modificationPage()]);
    $generator = app(SitemapGenerator::class);

    // Frequent writes must not starve publication: the build still publishes what it rendered.
    expect($generator->tryGeneratePending())->toBe(GenerationAttempt::Behind);
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);
    expect($published)->not->toContain('https://example.test/previous')
        ->and(SitemapChange::hasPending())->toBeTrue();

    expect($generator->tryGeneratePending())->toBe(GenerationAttempt::CaughtUp);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false)
        ->assertDontSee('https://example.test/previous', false);
});

it('renders entries outside any database transaction', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $levels = [];
    $entry = new CallbackSitemapEntry(function () use (&$levels): string {
        $levels[] = DB::transactionLevel();

        return 'https://example.test/entry';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    // Application code never runs inside the package's transactions, nor holds their locks.
    Bus::dispatchNow(new GenerateSitemap);

    expect($levels)->toBe([0]);
});

it('resumes a build killed while rendering without rendering finished entries again', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $renders = 0;
    $entry = new CallbackSitemapEntry(function () use (&$renders): string {
        $renders++;

        return 'https://example.test/entry';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class, SitemapPostsEntry::class]]);
    SitemapTestModel::query()->create();
    $generator = app(SitemapGenerator::class);
    $generator->generate();

    SitemapChanges::requestFullRebuild();
    Schema::rename('sitemap_test_models', 'unavailable_test_models');

    try {
        expect(fn () => $generator->generate())->toThrow(QueryException::class);
    } finally {
        Schema::rename('unavailable_test_models', 'sitemap_test_models');
    }

    expect($renders)->toBe(2)
        ->and(DB::table('sitemap_builds')->value('step'))->toBe('render');

    $generator->generate();

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/entry', false)
        ->assertSee('https://example.test/blog/1', false);
    expect($renders)->toBe(2)
        ->and(DB::table('sitemap_builds')->exists())->toBeFalse()
        ->and(DB::table('sitemap_build_entries')->exists())->toBeFalse()
        ->and(DB::table('sitemap_staged_urls')->exists())->toBeFalse();
});

it('removes cache publications that a killed build staged but never activated', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $cache = app(SitemapSnapshotCache::class);
    $publications = app(CachedPublications::class);
    Bus::dispatchNow(new GenerateSitemap);
    $abandoned = $publications->stage(2, SitemapFiles::fromArray(['sitemap.xml' => '<abandoned/>']));

    $this->travel(30)->minutes();
    $recent = $publications->stage(2, SitemapFiles::fromArray(['sitemap.xml' => '<recent/>']));
    $this->travel(31)->minutes();
    $this->artisan('sitemap:recover')->assertSuccessful();

    expect($publications->read($abandoned))->toBeNull()
        ->and($publications->read($recent)?->offsetGet('sitemap.xml'))->toBe('<recent/>');

    // The active publication is never removed, however old it is.
    $this->travel(1)->days();
    $this->artisan('sitemap:recover')->assertSuccessful();

    expect($publications->read($recent))->toBeNull()
        ->and($cache->cached()?->files['sitemap.xml'])->toContain('https://example.test/test');
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/test', false);
    Queue::assertNothingPushed();
});

it('removes superseded cache publications as soon as a newer revision is published', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $publications = app(CachedPublications::class);
    Bus::dispatchNow(new GenerateSitemap);
    $superseded = $publications->stage(1, SitemapFiles::fromArray(['sitemap.xml' => '<superseded/>']));
    $inFlight = $publications->stage(3, SitemapFiles::fromArray(['sitemap.xml' => '<in-flight/>']));

    // A full rebuild with new options publishes the next revision; an identical one would publish nothing.
    config(['laravel-sitemap.max_tags_per_sitemap' => 1]);
    SitemapChanges::requestFullRebuild();
    Bus::dispatchNow(new GenerateSitemap);

    expect(app(SitemapSnapshotCache::class)->activePublicationId()?->revision)->toBe(2)
        ->and($publications->read($superseded))->toBeNull()
        ->and($publications->read($inFlight)?->offsetGet('sitemap.xml'))->toBe('<in-flight/>');
});

function useDatabaseSitemapCache(): void
{
    Schema::create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config([
        'cache.stores.shared' => ['driver' => 'database', 'connection' => null, 'table' => 'cache', 'lock_table' => 'cache_locks'],
        'laravel-sitemap.cache_store' => 'shared',
    ]);
}

it('discards a publication that is already gone from a database cache store', function (): void {
    useDatabaseSitemapCache();
    $this->freezeSecond();
    $publications = app(CachedPublications::class);
    $publication = $publications->stage(1, SitemapFiles::fromArray(['sitemap.xml' => '<staged/>']));
    $publications->discard($publication);

    // MySQL reports rewriting an unchanged registry within the same second as no affected rows.
    $publications->discard($publication);

    expect($publications->read($publication))->toBeNull();
});

it('keeps a change pending when it commits after a build consumed a newer change', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $lateCommit = null;
    $entry = new CallbackSitemapEntry(function () use (&$url, &$lateCommit): string {
        if ($lateCommit !== null) {
            $lateCommit();
            $lateCommit = null;
        }

        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    SitemapChanges::record(['other']);
    $lateId = (int) DB::table('sitemap_changes')->value('id');
    Bus::dispatchNow(new GenerateSitemap);
    expect(PageModification::versionFor('other'))->toBe(1)
        ->and(SitemapChange::hasPending())->toBeFalse();

    SitemapChanges::record([$entry->modificationPage()]);
    // IDs are assigned before commit, so a slower transaction can commit a lower ID during the build.
    $lateCommit = static function () use ($lateId, $entry, &$url): void {
        DB::table('sitemap_changes')->insert([
            'id' => $lateId,
            'page' => $entry->modificationPage(),
            'full' => false,
            'changed_at' => now()->toDateTimeString(),
        ]);
        $url = 'https://example.test/current';
    };
    $generator = app(SitemapGenerator::class);

    expect($generator->tryGeneratePending())->toBe(GenerationAttempt::Behind)
        ->and(SitemapChange::hasPending())->toBeTrue()
        ->and(PageModification::versionFor($entry->modificationPage()))->toBe(2);

    expect($generator->tryGeneratePending())->toBe(GenerationAttempt::CaughtUp);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
    expect(SitemapChange::hasPending())->toBeFalse()
        ->and(PageModification::versionFor($entry->modificationPage()))->toBe(2);
});

it('does not make concurrent transactions that change the same page wait for each other', function (): void {
    Queue::fake([GenerateSitemap::class]);
    config(['database.connections.sitemap_concurrent' => config('database.connections.testing')]);
    $concurrent = DB::connection('sitemap_concurrent');
    $concurrent->statement('SET SESSION innodb_lock_wait_timeout = 1');

    try {
        DB::transaction(function () use ($concurrent): void {
            SitemapChanges::record(['blog']);

            $concurrent->transaction(static function () use ($concurrent): void {
                SitemapChange::record($concurrent->getName(), ['blog'], false);
            });
        });
    } finally {
        DB::purge('sitemap_concurrent');
    }

    expect(PageModification::versionFor('blog'))->toBe(2);
})->skip(getenv('SITEMAP_TEST_MYSQL') !== '1', 'Row lock waits need MySQL.');

it('does not let a build with an expired lock overwrite a newer publication', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $firstRender = true;
    $entry = new CallbackSitemapEntry(function () use (&$firstRender): string {
        if ($firstRender) {
            $firstRender = false;
            SitemapChanges::record(['callback']);

            $store = sitemapCacheStore();
            $store->lock(SitemapSnapshotCache::LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS)->forceRelease();
            Bus::dispatchNow(new GenerateSitemap);

            return 'https://example.test/previous';
        }

        return 'https://example.test/current';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    SitemapChanges::record([$entry->modificationPage()]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $publication = app(SitemapSnapshotCache::class)->cached();

    expect($publication?->files['sitemap.xml'])
        ->toContain('https://example.test/current')
        ->not->toContain('https://example.test/previous');

    // The overlapping build resumed the claimed batch; the change recorded meanwhile is next.
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->last());
    expect(SitemapChange::hasPending())->toBeFalse();
});

it('rejects a stale build when another worker already completed the same request', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $generator = app(SitemapGenerator::class);
    $firstRender = true;
    $entry = new CallbackSitemapEntry(function () use (&$firstRender, $generator): string {
        if ($firstRender) {
            $firstRender = false;
            app(SitemapSnapshotCache::class)->generationLock()->forceRelease();
            expect($generator->generate())->not->toBeNull()
                ->and(app(SitemapSnapshotCache::class)->cached()?->files['sitemap.xml'])->toContain('https://example.test/winner');

            return 'https://example.test/stale';
        }

        return 'https://example.test/winner';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    SitemapChanges::requestFullRebuild();

    expect($generator->generate())->toBeNull()
        ->and(DB::table('sitemap_staged_urls')->exists())->toBeFalse()
        ->and(DB::table('sitemap_urls')->pluck('xml')->implode(''))->not->toContain('https://example.test/stale');
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/winner', false)
        ->assertDontSee('https://example.test/stale', false);

    sitemapCacheStore()->flush();
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/winner', false);
});

it('publishes the snapshot before a later change can supersede it', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $generator = app(SitemapGenerator::class);
    $generator->generate();
    $url = 'https://example.test/current';
    SitemapChanges::record(['callback']);

    $snapshotWasWritten = false;
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$snapshotWasWritten): void {
        $sql = strtolower(ltrim($query->sql));

        if (str_starts_with($sql, 'insert') && str_contains($sql, 'sitemap_snapshots')) {
            $snapshotWasWritten = true;
        }
    });
    Event::listen(TransactionCommitted::class, function () use (&$snapshotWasWritten): void {
        if (! $snapshotWasWritten) {
            return;
        }

        $snapshotWasWritten = false;
        SitemapChanges::record(['callback']);
    });

    expect($generator->generate())->not->toBeNull()
        ->and(app(SitemapSnapshotCache::class)->cached()?->files['sitemap.xml'])
        ->toContain('https://example.test/current')
        ->and(SitemapChange::hasPending())->toBeTrue();

    sitemapCacheStore()->forget(SitemapSnapshotCache::CACHE_KEY);

    expect(app(SitemapSnapshotCache::class)->restore()?->files['sitemap.xml'])
        ->toContain('https://example.test/current');
});

it('stages the sitemap payload outside the database publication transaction', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $payloadWasStaged = false;
    $pointerWasActivated = false;

    Event::listen(WritingKey::class, function (WritingKey $event) use (&$payloadWasStaged, &$pointerWasActivated): void {
        if ($event->storeName !== 'sitemap') {
            return;
        }

        if ($event->key === SitemapSnapshotCache::CACHE_KEY) {
            expect(DB::transactionLevel())->toBeGreaterThan(0)
                ->and((new PublicationId($event->value))->revision)->toBe(1);
            $pointerWasActivated = true;

            return;
        }

        expect(DB::transactionLevel())->toBe(0);
        $payloadWasStaged = true;
    });

    try {
        Bus::dispatchNow(new GenerateSitemap);
    } finally {
        Event::forget(WritingKey::class);
    }

    expect($payloadWasStaged)->toBeTrue()
        ->and($pointerWasActivated)->toBeTrue();
});

it('does not expose a publication when its database transaction rolls back', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $this->get('/sitemap.xml')->assertOk()->assertSee($url, false);

    $url = 'https://example.test/uncommitted';
    SitemapChanges::record([$entry->modificationPage()]);
    $pointerWasWritten = false;

    Event::listen(WritingKey::class, function (WritingKey $event) use (&$pointerWasWritten): void {
        if ($event->key === SitemapSnapshotCache::CACHE_KEY) {
            $pointerWasWritten = true;
        }
    });
    Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
        $sql = strtolower(ltrim($query->sql));

        if (str_starts_with($sql, 'delete') && str_contains($sql, 'sitemap_changes')) {
            throw new RuntimeException('Simulated database failure before commit.');
        }
    });

    try {
        expect(fn () => Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole()))
            ->toThrow(RuntimeException::class, 'Simulated database failure before commit');
    } finally {
        Event::forget(WritingKey::class);
        Event::forget(QueryExecuted::class);
    }

    expect($pointerWasWritten)->toBeFalse();
    $this->get('/sitemap.xml')->assertOk()
        ->assertSee('https://example.test/previous', false)
        ->assertDontSee('https://example.test/uncommitted', false);
});

it('rejects generation inside an outer database transaction', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/committed';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    $generator = app(SitemapGenerator::class);
    $generator->generate();

    DB::beginTransaction();

    try {
        $url = 'https://example.test/rolled-back';
        SitemapChanges::record(['callback']);
        expect(fn () => $generator->generate())->toThrow(LogicException::class, 'outside a database transaction');
    } finally {
        DB::rollBack();
    }

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/committed', false)
        ->assertDontSee($url, false);
});

it('uses a custom model query for cold-start dates', function (): void {
    Queue::fake([GenerateSitemap::class]);
    DB::table('sitemap_test_models')->insert([
        ['created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00'],
        ['created_at' => '2026-01-04 00:00:00', 'updated_at' => '2026-01-04 00:00:00'],
    ]);
    $entry = new class extends SitemapTestEntry
    {
        /** @return list<Builder<SitemapTestModel>> */
        protected function trackedModelQueries(): array
        {
            return [SitemapTestModel::query()->where('id', 1)];
        }
    };

    expect($entry->getLastModificationDate()?->toDateTimeString())->toBe('2026-01-02 00:00:00');
    $this->travelTo(Carbon::parse('2026-01-03 UTC'));
    SitemapChanges::record([$entry->modificationPage()]);

    expect($entry->getLastModificationDate()?->toDateTimeString())->toBe('2026-01-03 00:00:00');
});

it('does not queue recovery when a cached sitemap is current', function (): void {
    Queue::fake([GenerateSitemap::class]);
    SitemapChanges::record(['test']);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();

    Queue::assertNotPushed(GenerateSitemap::class);
});

it('reconciles a current cache pointer without loading the XML payload', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);

    $reads = [];
    Event::listen([CacheHit::class, CacheMissed::class], static function (CacheHit|CacheMissed $event) use (&$reads): void {
        $reads[] = $event->key;
    });

    try {
        $this->artisan('sitemap:recover')->assertSuccessful();
    } finally {
        Event::forget(CacheHit::class);
        Event::forget(CacheMissed::class);
    }

    expect($reads)->toBe([]);
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('recovers after the database snapshot rolls back but the cache does not', function (string $mode): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/backup';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class], 'laravel-sitemap.generation' => $mode]);
    $generator = app(SitemapGenerator::class);
    $generator->generate();
    $tables = ['sitemap_snapshots', 'sitemap_published_files', 'sitemap_file_chunks', 'sitemap_urls', 'sitemap_segments', 'sitemap_builds', 'sitemap_page_modifications'];
    $backup = [];

    foreach ($tables as $table) {
        $backup[$table] = DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    $url = 'https://example.test/discarded';
    SitemapChanges::record(['callback']);
    $generator->generate();
    foreach ($backup as $table => $rows) {
        DB::table($table)->delete();
        DB::table($table)->insert($rows);
    }

    if ($mode === 'queue') {
        $this->artisan('sitemap:recover')->assertSuccessful();
    }

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/backup', false)
        ->assertDontSee($url, false);

    $url = 'https://example.test/new';
    SitemapChanges::record(['callback']);
    $generator->generate();
    $this->get('/sitemap.xml')->assertOk()->assertSee($url, false);
})->with(['queue', 'request']);

it('warms a missing payload even when the cache pointer is current', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);
    $cache = sitemapCacheStore();
    $pointer = $cache->get(SitemapSnapshotCache::CACHE_KEY);
    $cache->forget('sitemap:publication:'.$pointer);

    $this->artisan('sitemap:recover')->assertSuccessful();

    expect(app(SitemapSnapshotCache::class)->cached()?->files['sitemap.xml'])
        ->toContain('https://example.test/test');
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('recovers missing or invalid chunks without publishing partial XML', function (string $damage): void {
    Queue::fake([GenerateSitemap::class]);
    config(['laravel-sitemap.local_copy.enabled' => false]);
    Bus::dispatchNow(new GenerateSitemap);
    $previous = $this->get('/sitemap.xml')->assertOk()->getContent();
    $cache = sitemapCacheStore();
    $pointer = $cache->get(SitemapSnapshotCache::CACHE_KEY);
    $key = 'sitemap:publication:'.$pointer;
    $chunkKey = 'sitemap:file:'.$cache->get($key)['files']['sitemap.xml']['hash'].':0';

    if ($damage === 'missing') {
        $cache->forget($chunkKey);
    } elseif ($damage === 'corrupt') {
        $cache->forever($chunkKey, '<partial/>');
    } else {
        $manifest = $cache->get($key);
        unset($manifest['files']['sitemap.xml']['chunks']);
        $cache->forever($key, $manifest);
    }

    $this->get('/sitemap.xml')->assertOk()->assertContent($previous);
    expect(app(CachedPublications::class)->read(new PublicationId($pointer))?->offsetGet('sitemap.xml'))->toBe($previous);
    Queue::assertNotPushed(GenerateSitemap::class);
})->with(['missing', 'corrupt', 'malformed manifest']);

it('cleans up partial cache staging and resumes the build without rendering again', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $renders = 0;
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url, &$renders): string {
        $renders++;

        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    Bus::dispatchNow(new GenerateSitemap);
    $cache = sitemapCacheStore();
    $previous = $cache->get(SitemapSnapshotCache::CACHE_KEY);
    $url = 'https://example.test/recorded/'.str_repeat('x', 700_000);
    SitemapChanges::record([$entry->modificationPage()]);
    $written = [];
    Event::listen(WritingKey::class, static function (WritingKey $event) use (&$written): void {
        if ($event->storeName === 'sitemap' && str_starts_with($event->key, 'sitemap:file:')) {
            $written[] = $event->key;

            if (count($written) === 2) {
                throw new RuntimeException('Cache chunk rejected.');
            }
        }
    });

    try {
        expect(fn () => Bus::dispatchNow(new GenerateSitemap))->toThrow(RuntimeException::class, 'Cache chunk rejected.');
    } finally {
        Event::forget(WritingKey::class);
    }

    // The build stops before it commits, so readers keep the previous publication until it resumes.
    expect($cache->get(SitemapSnapshotCache::CACHE_KEY))->toBe($previous)
        ->and($cache->get($written[0]))->toBeNull()
        ->and(DB::table('sitemap_snapshots')->value('revision'))->toBe(1);
    $url = 'https://example.test/unrecorded';
    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/recorded/', false)->assertDontSee($url, false);
    expect($renders)->toBe(2)
        ->and(DB::table('sitemap_snapshots')->value('revision'))->toBe(2)
        ->and(DB::table('sitemap_builds')->exists())->toBeFalse()
        ->and(DB::table('sitemap_staged_urls')->exists())->toBeFalse();
});

it('loads only the requested file from a split shared-cache publication', function (): void {
    config([
        'laravel-sitemap.entries' => [SitemapTestEntry::class, SitemapPostsEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 1,
        'laravel-sitemap.local_copy.enabled' => false,
    ]);
    SitemapTestModel::create(['published' => true]);
    Bus::dispatchNow(new GenerateSitemap);
    $cache = sitemapCacheStore();
    $manifest = $cache->get('sitemap:publication:'.$cache->get(SitemapSnapshotCache::CACHE_KEY));
    $reads = [];
    Event::listen([CacheHit::class, CacheMissed::class], static function (CacheHit|CacheMissed $event) use (&$reads): void {
        $reads[] = $event->key;
    });
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $this->get('/sitemap_1.xml')->assertOk()->assertSee('/blog/1', false);
        expect(DB::getQueryLog())->toBeEmpty();
        $chunkReads = array_values(array_filter($reads, static fn (string $key): bool => str_starts_with($key, 'sitemap:file:')));
        expect($chunkReads)->toBe(['sitemap:file:'.$manifest['files']['sitemap_1.xml']['hash'].':0']);
    } finally {
        DB::disableQueryLog();
        Event::forget(CacheHit::class);
        Event::forget(CacheMissed::class);
    }
});

it('does not restore the sitemap from the database while another cold restore is active', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $store = sitemapCacheStore();
    $lock = $store->lock(SitemapSnapshotCache::RESTORE_LOCK_KEY, SitemapSnapshotCache::LOCK_TTL_SECONDS);
    expect($lock->get())->toBeTrue();

    $snapshotReads = 0;
    DB::listen(static function (QueryExecuted $query) use (&$snapshotReads): void {
        if (str_contains(strtolower($query->sql), 'sitemap_snapshots')) {
            $snapshotReads++;
        }
    });

    try {
        $this->get('/sitemap.xml')->assertServiceUnavailable()->assertHeader('Retry-After', '5');
    } finally {
        $lock->release();
    }

    expect($snapshotReads)->toBe(0);
    Queue::assertNotPushed(GenerateSitemap::class);
});

it('serves a cold read when acquiring the restore lock deadlocks', function (): void {
    useDatabaseSitemapCache();
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();
    sitemapCacheStore()->flush();
    // A crashed frontend left the restore lock behind, so acquiring it takes it over with an update.
    DB::table('cache_locks')->insert(['key' => sitemapCacheStore()->getPrefix().SitemapSnapshotCache::RESTORE_LOCK_KEY, 'owner' => 'crashed', 'expiration' => 0]);
    $deadlocks = 0;
    DB::listen(static function (QueryExecuted $query) use (&$deadlocks): void {
        if ($deadlocks === 0 && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'cache_locks')) {
            $deadlocks++;

            throw new QueryException($query->connectionName, $query->sql, $query->bindings, new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }
    });

    $this->get('/sitemap.xml')->assertOk()->assertContent($published);

    expect($deadlocks)->toBe(1);
});

it('serves the published sitemap when the cache is lost at any step of a build', function (): void {
    Queue::fake([GenerateSitemap::class]);
    config(['laravel-sitemap.local_copy.enabled' => false]);
    $url = 'https://example.test/published';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    Bus::dispatchNow(new GenerateSitemap);
    $published = $this->get('/sitemap.xml')->assertOk()->getContent();

    $url = 'https://example.test/pending';
    SitemapChanges::record(['callback']);
    $steps = [];

    do {
        $job = new GenerateSitemap;
        $job->timeout = 0;
        Bus::dispatchNow($job);
        $step = DB::table('sitemap_builds')->value('step');

        if (is_string($step)) {
            $steps[] = $step;
            sitemapCacheStore()->flush();
            $this->get('/sitemap.xml')->assertOk()->assertContent($published);
        }
    } while (is_string($step) && count($steps) < 50);

    expect($steps)->toContain('insert', 'place', 'assemble');
    $this->get('/sitemap.xml')->assertOk()->assertSee($url, false)->assertDontSee('https://example.test/published', false);
});

it('stores only the files of the published sitemap and its child sitemaps', function (): void {
    Queue::fake([GenerateSitemap::class]);
    config(['laravel-sitemap.max_tags_per_sitemap' => 3]);
    useCountingPostsEntry(10);
    $storedFiles = static fn (): array => DB::table('sitemap_file_chunks')->distinct()->orderBy('hash')->pluck('hash')->all();
    $namedFiles = static fn (): array => DB::table('sitemap_published_files')->pluck('hash')
        ->merge(DB::table('sitemap_segments')->pluck('hash'))->unique()->sort()->values()->all();
    Bus::dispatchNow(new GenerateSitemap);

    expect(DB::table('sitemap_published_files')->count())->toBe(5)
        ->and($storedFiles())->toBe($namedFiles());

    SitemapTestModel::query()->whereKey(range(4, 10))->delete();
    SitemapTestModel::query()->whereKey(1)->update(['updated_at' => now()->addDay()]);
    SitemapChanges::record(['posts']);
    Bus::dispatchNow(new GenerateSitemap);

    expect(DB::table('sitemap_published_files')->pluck('name')->all())->toBe(['sitemap.xml'])
        ->and($storedFiles())->toBe($namedFiles())
        ->and(count($storedFiles()))->toBe(1);
    sitemapCacheStore()->flush();
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/blog/3', false)
        ->assertDontSee('https://example.test/blog/4', false);
});

it('records a durable rebuild when generation is requested', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);

    $this->artisan('sitemap:generate')->assertSuccessful();
    Queue::assertPushed(GenerateSitemap::class);

    Queue::fake([GenerateSitemap::class]);
    $this->artisan('sitemap:recover')->assertSuccessful();
    Queue::assertPushed(GenerateSitemap::class);
});

it('invalidates only pages referencing a changed media item', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $entry = new class extends SitemapTestEntry
    {
        public function usesMedia(int|string $id): bool
        {
            return $id === 42;
        }
    };
    $unrelatedEntry = new class extends SitemapTestEntry
    {
        public function modificationPage(): ?string
        {
            return 'other';
        }
    };
    config(['laravel-sitemap.entries' => [$entry::class, $unrelatedEntry::class]]);

    $readPage = static fn (string $page, string $content): string => PageCache::remember(
        $page, "fixture:{$page}", ['pages'], fn () => $content,
    );
    $readPage('test', 'before');
    $readPage('other', 'before');

    app(LaravelSitemap::class)->mediaChanged(17);
    expect($readPage('test', 'after'))->toBe('before');
    Queue::assertNotPushed(GenerateSitemap::class);

    app(LaravelSitemap::class)->mediaChanged(42);
    expect($readPage('test', 'after'))->toBe('after')
        ->and($readPage('other', 'after'))->toBe('before');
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

function insertSitemapChanges(int $count, ?string $page, bool $full = false): void
{
    foreach (array_chunk(range(1, $count), 500) as $chunk) {
        // Distinct models, so no change supersedes another.
        DB::table('sitemap_changes')->insert(array_map(static fn (int $second): array => [
            'page' => $page,
            'model' => $page === null ? null : 'App\\Models\\Post',
            'model_key' => $page === null ? null : (string) $second,
            'full' => $full,
            'changed_at' => Carbon::parse('2026-01-01')->addSeconds($second)->toDateTimeString(),
        ], $chunk));
    }
}

function useBacklogEntry(string &$url): void
{
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
}

it('drains a backlog larger than one build in bounded builds within one job', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    useBacklogEntry($url);
    Bus::dispatchNow(new GenerateSitemap);
    $revision = app(SitemapSnapshotStore::class)->publishedRevision();

    insertSitemapChanges(SitemapChangeBatch::MAX_CHANGES + 1, 'other');
    $url = 'https://example.test/current';
    SitemapChanges::requestFullRebuild();
    Queue::fake([GenerateSitemap::class]);
    $claims = 0;
    DB::listen(static function (QueryExecuted $query) use (&$claims): void {
        $claims += preg_match('/^update [`"]sitemap_changes[`"] set [`"]batch[`"]/', $query->sql);
    });

    Bus::dispatchNow(new GenerateSitemap);

    // Two builds: the first consumes the oldest changes, which outdate no entry, without
    // republishing; the second takes the rest with the full rebuild and publishes once.
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
    expect(app(SitemapSnapshotStore::class)->publishedRevision())->toBe($revision + 1)
        ->and($claims)->toBe(intdiv(SitemapChangeBatch::MAX_CHANGES, 10_000) + 1)
        ->and(SitemapChange::hasPending())->toBeFalse()
        ->and(PageModification::versionFor('other'))->toBe(SitemapChangeBatch::MAX_CHANGES + 1);
    Queue::assertNothingPushed();
});

it('hands the rest of a backlog to a new job once its time budget is spent', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    useBacklogEntry($url);
    Bus::dispatchNow(new GenerateSitemap);
    $revision = app(SitemapSnapshotStore::class)->publishedRevision();

    insertSitemapChanges(SitemapChangeBatch::MAX_CHANGES + 1, 'other');
    Queue::fake([GenerateSitemap::class]);
    $job = new GenerateSitemap;
    $job->timeout = 0;

    Bus::dispatchNow($job);

    // Even without budget the job advanced the build one batch; the new job resumes it.
    expect(DB::table('sitemap_builds')->value('step'))->not->toBe('render')
        ->and(DB::table('sitemap_changes')->count())->toBe(SitemapChangeBatch::MAX_CHANGES + 1);
    Queue::assertPushed(GenerateSitemap::class, 1);

    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);

    expect(app(SitemapSnapshotStore::class)->publishedRevision())->toBe($revision)
        ->and(SitemapChange::hasPending())->toBeFalse()
        ->and(DB::table('sitemap_builds')->exists())->toBeFalse()
        ->and(PageModification::versionFor('other'))->toBe(SitemapChangeBatch::MAX_CHANGES + 1);
    Queue::assertNothingPushed();
});

it('retries a failed build with the changes it claimed and leaves a late change for the next build', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    SitemapChanges::record(['other']);
    $lateId = (int) DB::table('sitemap_changes')->value('id');
    Bus::dispatchNow(new GenerateSitemap);
    SitemapChanges::requestFullRebuild();

    // Fail within the commit, after the rendered URLs were staged.
    $failCommit = true;
    View::composer('laravel-sitemap::urlset', static function () use (&$failCommit): void {
        if ($failCommit) {
            throw new RuntimeException('Sitemap commit failed.');
        }
    });

    try {
        expect(fn () => Bus::dispatchNow(new GenerateSitemap))
            ->toThrow(RuntimeException::class, 'Sitemap commit failed.');
    } finally {
        $failCommit = false;
    }
    expect(DB::table('sitemap_builds')->exists())->toBeTrue();

    // A slower transaction commits a lower ID after the failed build claimed its changes.
    $url = 'https://example.test/current';
    DB::table('sitemap_changes')->insert([
        'id' => $lateId,
        'page' => null,
        'full' => true,
        'changed_at' => now()->toDateTimeString(),
    ]);
    $generator = app(SitemapGenerator::class);

    expect($generator->tryGeneratePending())->toBe(GenerationAttempt::Behind);
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/previous', false);
    expect(DB::table('sitemap_changes')->pluck('id')->all())->toBe([$lateId]);

    expect($generator->tryGeneratePending())->toBe(GenerationAttempt::CaughtUp);

    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/current', false);
    expect(SitemapChange::hasPending())->toBeFalse();
});

/** A posts entry that records the keys it renders and can run a callback mid-render. */
function useCountingPostsEntry(int $posts): SitemapPostsEntry
{
    $entry = new class extends SitemapPostsEntry
    {
        /** @var list<int|string> */
        public array $rendered = [];

        /** @var (Closure(): void)|null */
        public ?Closure $whileRendering = null;

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $whileRendering = $this->whileRendering;
            $this->whileRendering = null;

            if ($whileRendering !== null) {
                $whileRendering();
            }

            foreach (parent::urlsByItem($keys, $afterKey, $untilKey) as $key => $urls) {
                $this->rendered[] = $key;

                yield $key => $urls;
            }
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $now = now()->toDateTimeString();
    foreach (array_chunk(range(1, $posts), 500) as $ids) {
        SitemapTestModel::query()->insert(array_map(static fn (int $id): array => ['id' => $id, 'published' => true, 'created_at' => $now, 'updated_at' => $now], $ids));
    }

    return $entry;
}

/** Run a render job as a queue worker would, with the given time budget. */
function workRenderJob(RenderSitemapEntry $job, int $timeout = 90): void
{
    (new UniqueLock(app(Repository::class)))->release($job);
    $job->withFakeQueueInteractions();
    $job->timeout = $timeout;
    app()->call([$job, 'handle']);
}

it('renders a large entry in chunks that free workers lease in parallel, enlisting one job at a time', function (): void {
    $entry = useCountingPostsEntry(2500);
    Queue::fake([GenerateSitemap::class, RenderSitemapEntry::class]);
    $coordinator = new GenerateSitemap;
    $coordinator->timeout = 0;

    Bus::dispatchNow($coordinator);

    // The coordinator renders one chunk and enlists one worker for the rest.
    expect($entry->rendered)->toHaveCount(1000)
        ->and(app(SitemapSnapshotStore::class)->publishedRevision())->toBeNull();
    Queue::assertPushed(RenderSitemapEntry::class, 1);

    $first = Queue::pushed(RenderSitemapEntry::class)->sole();
    Queue::fake([GenerateSitemap::class, RenderSitemapEntry::class]);
    workRenderJob($first, timeout: 0);

    // The worker enlists the next one while chunks are left, but never queues a second.
    expect($entry->rendered)->toHaveCount(2000);
    Queue::assertPushed(RenderSitemapEntry::class, 1);
    Queue::assertNotPushed(GenerateSitemap::class);

    $second = Queue::pushed(RenderSitemapEntry::class)->sole();
    Queue::fake([GenerateSitemap::class, RenderSitemapEntry::class]);
    $entry->whileRendering = function () use ($second, $entry): void {
        // Another worker finds the last chunk leased and leaves it alone...
        workRenderJob(new RenderSitemapEntry($second->build, $second->entryKey));
        expect($entry->rendered)->toHaveCount(2000);

        // ...until the lease lapses, as if this worker died, and it renders the chunk instead.
        $this->travel(121)->seconds();
        workRenderJob(new RenderSitemapEntry($second->build, $second->entryKey));
        expect($entry->rendered)->toHaveCount(2500);
    };
    workRenderJob($second);

    // The slow worker rendered the chunk too, but only the first worker to finish staged it.
    expect(DB::table('sitemap_staged_urls')->count())->toBe(2500)
        ->and(DB::table('sitemap_build_chunks')->exists())->toBeFalse();
    Queue::assertNotPushed(RenderSitemapEntry::class);
    Queue::assertPushed(GenerateSitemap::class);

    Bus::dispatchNow(new GenerateSitemap);

    expect(substr_count($this->get('/sitemap.xml')->assertOk()->getContent() ?: '', '<url>'))->toBe(2500)
        ->and(app(SitemapSnapshotStore::class)->publishedRevision())->toBe(1)
        ->and(DB::table('sitemap_builds')->exists())->toBeFalse()
        ->and(DB::table('sitemap_staged_urls')->exists())->toBeFalse();
});

it('renders a small entry within the build job, enlisting no render job', function (): void {
    useCountingPostsEntry(10);
    Queue::fake([GenerateSitemap::class, RenderSitemapEntry::class]);

    Bus::dispatchNow(new GenerateSitemap);

    expect(app(SitemapSnapshotStore::class)->publishedRevision())->toBe(1);
    Queue::assertNothingPushed();
});

it('releases the chunk of a render that failed so the next worker renders it at once', function (): void {
    $entry = useCountingPostsEntry(10);
    $entry->whileRendering = static function (): void {
        throw new RuntimeException('Render failed.');
    };
    Queue::fake([GenerateSitemap::class, RenderSitemapEntry::class]);

    expect(fn () => Bus::dispatchNow(new GenerateSitemap))->toThrow(RuntimeException::class, 'Render failed.');
    Bus::dispatchNow(new GenerateSitemap);

    expect($entry->rendered)->toHaveCount(10)
        ->and(app(SitemapSnapshotStore::class)->publishedRevision())->toBe(1);
});

it('discards a parallel render that a publication overtook', function (): void {
    $entry = useCountingPostsEntry(2500);
    Queue::fake([GenerateSitemap::class, RenderSitemapEntry::class]);
    $coordinator = new GenerateSitemap;
    $coordinator->timeout = 0;
    Bus::dispatchNow($coordinator);
    $stale = Queue::pushed(RenderSitemapEntry::class)->sole();

    app(SitemapGenerator::class)->generate();
    $rendered = count($entry->rendered);
    workRenderJob($stale);

    expect($entry->rendered)->toHaveCount($rendered)
        ->and(DB::table('sitemap_builds')->exists())->toBeFalse()
        ->and(DB::table('sitemap_build_chunks')->exists())->toBeFalse()
        ->and(DB::table('sitemap_staged_urls')->exists())->toBeFalse();
});

it('folds later changes of the same items and pages into the build that claims the earlier ones', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $url = 'https://example.test/previous';
    useBacklogEntry($url);
    app(SitemapGenerator::class)->generate();

    insertSitemapChanges(SitemapChangeBatch::MAX_CHANGES - 1, 'other');
    SitemapChanges::record(['pages']);
    // Newer changes of claimed models, of a claimed whole page, and of a model not claimed yet.
    insertSitemapChanges(500, 'other');
    DB::table('sitemap_changes')->insert([
        ['page' => 'pages', 'model' => 'App\\Models\\Page', 'model_key' => '1', 'full' => false, 'changed_at' => now()->toDateTimeString()],
        ['page' => 'other', 'model' => 'App\\Models\\Post', 'model_key' => (string) SitemapChangeBatch::MAX_CHANGES, 'full' => false, 'changed_at' => now()->toDateTimeString()],
    ]);
    $versions = [PageModification::versionFor('other'), PageModification::versionFor('pages')];

    expect(app(SitemapGenerator::class)->tryGeneratePending())->toBe(GenerationAttempt::Behind)
        ->and(DB::table('sitemap_changes')->pluck('model_key')->all())->toBe([(string) SitemapChangeBatch::MAX_CHANGES])
        // Folded changes still count, so page versions never go back.
        ->and([PageModification::versionFor('other'), PageModification::versionFor('pages')])->toBe($versions);
});

it('tells clients to revalidate while a recorded change is not yet published', function (): void {
    Queue::fake([GenerateSitemap::class]);
    Bus::dispatchNow(new GenerateSitemap);
    $this->get('/sitemap.xml')->assertOk()->assertHeader('Cache-Control', 'max-age=60, public, stale-if-error=86400, stale-while-revalidate=60');

    SitemapChanges::record(['test']);

    $this->get('/sitemap.xml')->assertOk()->assertHeader('Cache-Control', 'no-cache, public, stale-if-error=86400');

    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap.xml')->assertOk()->assertHeader('Cache-Control', 'max-age=60, public, stale-if-error=86400, stale-while-revalidate=60');
});

it('queues one build however often a missing sitemap is requested before or while it builds', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $requestsWhileBuilding = 0;
    $entry = new CallbackSitemapEntry(function () use (&$requestsWhileBuilding): string {
        foreach (range(1, 20) as $request) {
            $this->get('/sitemap.xml')->assertStatus(503);
            $requestsWhileBuilding++;
        }

        return 'https://example.test/page';
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    foreach (range(1, 20) as $request) {
        $this->get('/sitemap.xml')->assertStatus(503);
    }
    $job = Queue::pushed(GenerateSitemap::class)->sole();

    // A worker releases the job's uniqueness lock as it starts processing.
    (new UniqueLock(app(Repository::class)))->release($job);
    Bus::dispatchNow($job);

    expect($requestsWhileBuilding)->toBe(20);
    Queue::assertPushed(GenerateSitemap::class, 1);
    $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/page', false);
});

it('lets the next reader queue a build once a build finds nothing left to do', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $this->get('/sitemap.xml')->assertStatus(503);
    $job = Queue::pushed(GenerateSitemap::class)->sole();
    (new UniqueLock(app(Repository::class)))->release($job);
    Bus::dispatchNow($job);

    // A change no writer queued a build for, found by readers after the cached pointer was lost.
    insertSitemapChanges(1, 'other');
    sitemapCacheStore()->forget(SitemapSnapshotCache::CACHE_KEY);
    Queue::fake([GenerateSitemap::class]);
    $this->get('/sitemap.xml')->assertOk();
    $this->get('/sitemap.xml')->assertOk();

    Queue::assertPushed(GenerateSitemap::class, 1);
});

it('lets readers queue a build again once a build job fails for good', function (): void {
    Queue::fake([GenerateSitemap::class]);
    $this->get('/sitemap.xml')->assertStatus(503);
    $job = Queue::pushed(GenerateSitemap::class)->sole();
    (new UniqueLock(app(Repository::class)))->release($job);

    $job->failed(new RuntimeException('Out of retries'));
    Queue::fake([GenerateSitemap::class]);
    $this->get('/sitemap.xml')->assertStatus(503);

    Queue::assertPushed(GenerateSitemap::class, 1);
});

it('serves the last publication without waiting while another process builds on request', function (): void {
    config(['laravel-sitemap.generation' => 'request']);
    app(SitemapGenerator::class)->generate();
    SitemapChanges::record(['test']);
    $lock = app(SitemapSnapshotCache::class)->generationLock();
    expect($lock->get())->toBeTrue();

    try {
        $started = microtime(true);
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/test', false)
            ->assertHeader('Cache-Control', 'no-cache, public, stale-if-error=86400');
        expect(microtime(true) - $started)->toBeLessThan(1.0);
    } finally {
        $lock->release();
    }
});

it('tells clients to revalidate after a request build leaves part of a backlog pending', function (): void {
    config(['laravel-sitemap.generation' => 'request']);
    $url = 'https://example.test/previous';
    useBacklogEntry($url);
    app(SitemapGenerator::class)->generate();
    insertSitemapChanges(SitemapChangeBatch::MAX_CHANGES + 1, 'callback');
    $url = 'https://example.test/current';

    $this->get('/sitemap.xml')->assertOk()->assertSee($url, false)
        ->assertHeader('Cache-Control', 'no-cache, public, stale-if-error=86400');
    expect(SitemapChange::hasPending())->toBeTrue();
});
