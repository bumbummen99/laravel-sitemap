<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\CallbackSitemapEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
        'laravel-sitemap.entries' => [SitemapTestEntry::class],
    ]);

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
    Queue::fake([GenerateSitemap::class]);
});

const DEFAULT_SITEMAP_CACHE_CONTROL = 'max-age=60, public, stale-if-error=86400, stale-while-revalidate=60';

it('lets clients and shared caches store a published sitemap', function (string $method): void {
    Bus::dispatchNow(new GenerateSitemap);

    $response = $this->call($method, '/sitemap.xml')->assertOk()
        ->assertHeader('Cache-Control', DEFAULT_SITEMAP_CACHE_CONTROL)
        ->assertHeaderMissing('Set-Cookie');

    expect($response->headers->get('ETag'))->toMatch('/\A"[a-f0-9]{32}"\z/');
})->with(['GET', 'HEAD']);

it('answers a matching conditional request with 304 and no body', function (string $method): void {
    Bus::dispatchNow(new GenerateSitemap);
    $etag = $this->get('/sitemap.xml')->assertOk()->headers->get('ETag');

    $response = $this->call($method, '/sitemap.xml', server: ['HTTP_IF_NONE_MATCH' => $etag])
        ->assertStatus(304)
        ->assertHeader('ETag', $etag)
        ->assertHeader('Cache-Control', DEFAULT_SITEMAP_CACHE_CONTROL);

    expect($response->getContent())->toBe('');
})->with(['GET', 'HEAD']);

it('matches a weak validator from a compressing proxy and any listed validator', function (): void {
    Bus::dispatchNow(new GenerateSitemap);
    $etag = $this->get('/sitemap.xml')->assertOk()->headers->get('ETag');

    $this->get('/sitemap.xml', ['If-None-Match' => 'W/'.$etag])->assertStatus(304);
    $this->get('/sitemap.xml', ['If-None-Match' => '"outdated", '.$etag])->assertStatus(304);
});

it('serves the full sitemap when the client validator is outdated', function (): void {
    $url = 'https://example.test/previous';
    $entry = new CallbackSitemapEntry(function () use (&$url): string {
        return $url;
    });
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    Bus::dispatchNow(new GenerateSitemap);
    $previousEtag = $this->get('/sitemap.xml')->assertOk()->headers->get('ETag');

    $url = 'https://example.test/current';
    SitemapChanges::record([$entry->modificationPage()]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $response = $this->get('/sitemap.xml', ['If-None-Match' => $previousEtag])->assertOk()
        ->assertSee('https://example.test/current', false);

    expect($response->headers->get('ETag'))->not->toBe($previousEtag);
});

it('gives each child sitemap of an index its own validator', function (): void {
    config([
        'laravel-sitemap.entries' => [SitemapPostsEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 1,
    ]);
    SitemapTestModel::withoutEvents(function (): void {
        SitemapTestModel::query()->create();
        SitemapTestModel::query()->create();
    });
    Bus::dispatchNow(new GenerateSitemap);

    $etags = array_map(
        fn (string $path): ?string => $this->get($path)->assertOk()
            ->assertHeader('Cache-Control', DEFAULT_SITEMAP_CACHE_CONTROL)
            ->headers->get('ETag'),
        ['/sitemap.xml', '/sitemap_0.xml', '/sitemap_1.xml'],
    );

    expect(array_unique($etags))->toHaveCount(3);
    $this->get('/sitemap_1.xml', ['If-None-Match' => $etags[2]])->assertStatus(304);
    $this->get('/sitemap_1.xml', ['If-None-Match' => $etags[1]])->assertOk();
});

it('applies the configured cache lifetimes', function (): void {
    config(['laravel-sitemap.http_cache' => [
        'max_age' => 0,
        'stale_while_revalidate' => 60,
        'stale_if_error' => 0,
    ]]);
    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, public, stale-if-error=0, stale-while-revalidate=60');
});

it('prevents caching of unavailable and missing sitemaps', function (): void {
    $this->get('/sitemap.xml')->assertStatus(503)->assertHeader('Cache-Control', 'no-store, private');
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

    $this->get('/sitemap_0.xml')->assertNotFound()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeaderMissing('ETag');
});

it('rejects invalid cache lifetimes', function (mixed $value): void {
    config(['laravel-sitemap.http_cache.max_age' => $value]);
    $this->withoutExceptionHandling();

    $this->get('/sitemap.xml');
})->with([
    'negative' => [-1],
    'string' => ['300'],
    'null' => [null],
])->throws(LogicException::class, 'The sitemap HTTP cache max_age must be a non-negative integer.');
