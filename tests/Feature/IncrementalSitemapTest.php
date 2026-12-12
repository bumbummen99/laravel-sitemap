<?php

declare(strict_types=1);

use Illuminate\Cache\Events\WritingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\CallbackSitemapEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
        'laravel-sitemap.max_tags_per_sitemap' => 2,
    ]);

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
    Queue::fake([GenerateSitemap::class]);

    $this->renderedKeys = [];
    $rendered = &$this->renderedKeys;
    $entry = new class($rendered) extends SitemapPostsEntry
    {
        /** @param list<list<string>|null> $rendered */
        public function __construct(private array &$rendered) {}

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys, $afterKey, $untilKey);
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $this->travelTo(Carbon::parse('2026-01-01 UTC'));
    foreach (range(1, 4) as $ignored) {
        SitemapTestModel::query()->create(['published' => true]);
    }
    Bus::dispatchNow(new GenerateSitemap);
    $this->renderedKeys = [];
});

it('re-renders only the edited model and re-uploads only its child sitemap and the index', function (): void {
    $segments = DB::table('sitemap_segments')->orderBy('segment')->get(['segment', 'hash', 'modified_at'])->all();
    $written = [];
    Event::listen(WritingKey::class, static function (WritingKey $event) use (&$written): void {
        if (str_starts_with($event->key, 'sitemap:file:')) {
            $written[] = $event->key;
        }
    });

    $this->travelTo(Carbon::parse('2026-01-02 UTC'));
    SitemapTestModel::query()->findOrFail(3)->touch();
    Bus::dispatchNow(new GenerateSitemap);

    $after = DB::table('sitemap_segments')->orderBy('segment')->get(['segment', 'hash', 'modified_at'])->all();
    $manifest = sitemapCacheStore()->get('sitemap:publication:'.sitemapCacheStore()->get(SitemapSnapshotCache::CACHE_KEY));
    expect($this->renderedKeys)->toBe([['3']])
        ->and($after[0])->toEqual($segments[0])
        ->and($after[1]->hash)->not->toBe($segments[1]->hash)
        ->and($written)->toEqualCanonicalizing([
            'sitemap:file:'.$manifest['files']['sitemap.xml']['hash'].':0',
            'sitemap:file:'.$manifest['files']['sitemap_1.xml']['hash'].':0',
        ]);
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/blog/3', false);
});

it('removes the URLs of unpublished and deleted models without rendering the others', function (): void {
    SitemapTestModel::query()->findOrFail(2)->update(['published' => false]);
    SitemapTestModel::query()->findOrFail(4)->delete();
    Bus::dispatchNow(new GenerateSitemap);
    sitemapCacheStore()->flush();

    expect(collect($this->renderedKeys)->flatten()->sort()->values()->all())->toBe(['2', '4']);
    $listed = $this->get('/sitemap_0.xml')->assertOk()->getContent().$this->get('/sitemap_1.xml')->assertOk()->getContent();
    expect($listed)->toContain('https://example.test/blog/1</loc>', 'https://example.test/blog/3</loc>')
        ->not->toContain('https://example.test/blog/2</loc>')
        ->not->toContain('https://example.test/blog/4</loc>');
});

it('lists a URL once and promotes its duplicate when the listed one is removed', function (): void {
    $posts = config('laravel-sitemap.entries')[0];
    $duplicate = new CallbackSitemapEntry(fn (): string => 'https://example.test/blog/1');
    app()->instance($duplicate::class, $duplicate);
    config(['laravel-sitemap.entries' => [$posts, $duplicate::class]]);
    Bus::dispatchNow(new GenerateSitemap);

    $locations = static fn (): string => collect(['/sitemap_0.xml', '/sitemap_1.xml', '/sitemap_2.xml'])
        ->map(fn (string $path): string => (string) test()->get($path)->getContent())->implode('');
    expect(substr_count($locations(), '<loc>https://example.test/blog/1</loc>'))->toBe(1);

    SitemapTestModel::query()->findOrFail(1)->delete();
    Bus::dispatchNow(new GenerateSitemap);

    expect(substr_count($locations(), '<loc>https://example.test/blog/1</loc>'))->toBe(1);
});

it('re-renders only the models a bulk change records by key', function (): void {
    // A bulk update fires no model events; the application records the changed keys itself.
    SitemapTestModel::query()->whereIn('id', [1, 4])->update(['updated_at' => Carbon::parse('2026-01-02 UTC')]);
    SitemapChanges::recordKeys(['posts'], SitemapTestModel::class, [1, 4]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->last());

    expect($this->renderedKeys)->toBe([['1', '4']]);
    $this->get('/sitemap.xml')->assertOk();
    $this->get('/sitemap_0.xml')->assertOk()->assertSee('2026-01-02', false);
});

it('maps a change of a related model to the listed models it outdates', function (): void {
    $rendered = &$this->renderedKeys;
    $entry = new class($rendered) extends SitemapPostsEntry
    {
        /** @param list<list<string>|null> $rendered */
        public function __construct(private array &$rendered) {}

        public function outdatedItemKeys(string $model, array $keys): ?iterable
        {
            // E.g. an author renamed on every post they wrote.
            return $model === User::class ? [2, 3] : parent::outdatedItemKeys($model, $keys);
        }

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys, $afterKey, $untilKey);
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    app(SitemapGenerator::class)->generate();
    $this->renderedKeys = [];

    SitemapChanges::recordKeys(['posts'], User::class, [7]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->last());

    expect($this->renderedKeys)->toBe([['2', '3']]);
});

/** Publish the posts entry beside a fixed entry, which deployments always re-render. */
function publishBesideFixedEntry(): void
{
    $fixed = new class extends SitemapEntry
    {
        public function modificationPage(): ?string
        {
            return null;
        }

        public function getUrl(): string
        {
            return 'https://example.test/about';
        }
    };
    config([
        'laravel-sitemap.entries' => [...config('laravel-sitemap.entries'), $fixed::class],
        'laravel-sitemap.deployment_baseline' => true,
    ]);
    SitemapChanges::requestFullRebuild();
    Bus::dispatchNow(new GenerateSitemap);
    test()->renderedKeys = [];
}

/** @return list<string> */
function modelQueriesDuring(Closure $generate): array
{
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'sitemap_test_models')) {
            $queries[] = $query->sql;
        }
    });

    $generate();

    return $queries;
}

it('re-renders fixed entries on deployment without querying the models of unchanged model entries', function (): void {
    publishBesideFixedEntry();
    $this->travelTo(Carbon::parse('2026-02-01 UTC'));

    $queries = modelQueriesDuring(function (): void {
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);
    });

    expect($queries)->toBe([])
        ->and($this->renderedKeys)->toBe([]);
    $this->get('/sitemap_2.xml')->assertOk()
        ->assertSee('https://example.test/about', false)
        ->assertSee('<lastmod>2026-02-01T00:00:00+00:00</lastmod>', false);
});

it('re-renders an entry listing models on deployment only when its code fingerprint changed', function (): void {
    publishBesideFixedEntry();
    Route::get('/blog/{post}', static fn (): string => '')->name('blog.post');
    app('router')->getRoutes()->refreshNameLookups();

    $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);
    $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);

    expect($this->renderedKeys)->toBe([null]);
});

it('re-renders only the requested entry without changing its page date', function (): void {
    $page = DB::table('sitemap_page_modifications')->where('page', 'posts')->first();

    $this->travelTo(Carbon::parse('2026-02-01 UTC'));
    $this->artisan('sitemap:generate', ['--entry' => [config('laravel-sitemap.entries')[0]]])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);

    expect($this->renderedKeys)->toBe([null])
        ->and(DB::table('sitemap_page_modifications')->where('page', 'posts')->first())->toEqual($page);
    $this->artisan('sitemap:generate', ['--entry' => ['App\\Missing']])
        ->expectsOutput('The sitemap entry [App\\Missing] is not configured.')
        ->assertFailed();
});
