<?php

declare(strict_types=1);

use Illuminate\Cache\Events\WritingKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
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

        public function urlsByItem(?array $keys = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys);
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
