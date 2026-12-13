<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;

final class DailySitemapPostsEntry extends SitemapPostsEntry
{
    protected function sitemapGroupFor(Model $model): ?string
    {
        return 'posts-'.Carbon::parse($model->getAttribute('created_at'))->format('Y-m-d');
    }
}

final class PagesSitemapEntry extends SitemapTestEntry
{
    public ?string $sitemapGroup = 'pages';
}

final class InvalidGroupSitemapEntry extends SitemapPostsEntry
{
    public ?string $sitemapGroup = 'Posts_2026';
}

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
    ]);
    Queue::fake([GenerateSitemap::class]);

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
});

/** @return list<string> */
function sitemapIndexPaths(string $xml): array
{
    $paths = [];

    foreach ((new SimpleXMLElement($xml))->sitemap as $child) {
        $paths[] = (string) parse_url((string) $child->loc, PHP_URL_PATH);
    }

    return $paths;
}

it('publishes a single sitemap when no entry defines groups', function (): void {
    config(['laravel-sitemap.entries' => [SitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00'],
        ['published' => true, 'created_at' => '2026-01-02 08:00:00', 'updated_at' => '2026-01-02 08:00:00'],
    ]);

    Bus::dispatchNow(new GenerateSitemap);

    $this->get('/sitemap.xml')->assertOk()->assertSee('<urlset', false)
        ->assertSee('https://example.test/blog/1', false)->assertSee('https://example.test/blog/2', false);
});

it('splits grouped urls into one child sitemap per group', function (): void {
    config(['laravel-sitemap.entries' => [DailySitemapPostsEntry::class, SitemapTestEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00'],
        ['published' => true, 'created_at' => '2026-01-02 08:00:00', 'updated_at' => '2026-01-02 08:00:00'],
    ]);

    Bus::dispatchNow(new GenerateSitemap);

    expect(sitemapIndexPaths($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe([
        '/sitemap_0.xml',
        '/sitemap-posts-2026-01-01.xml',
        '/sitemap-posts-2026-01-02.xml',
    ]);
    $this->get('/sitemap_0.xml')->assertOk()->assertSee('https://example.test/test', false)
        ->assertDontSee('https://example.test/blog/', false);
    $this->get('/sitemap-posts-2026-01-01.xml')->assertOk()
        ->assertSee('https://example.test/blog/1', false)->assertSee('https://example.test/blog/2', false)
        ->assertDontSee('https://example.test/blog/3', false);
    $this->get('/sitemap-posts-2026-01-02.xml')->assertOk()
        ->assertSee('https://example.test/blog/3', false)->assertDontSee('https://example.test/blog/1', false);
    $this->get('/sitemap-posts-2026-01-03.xml')->assertNotFound();
});

it('uses the entry group for every url of an entry', function (): void {
    config(['laravel-sitemap.entries' => [PagesSitemapEntry::class]]);

    Bus::dispatchNow(new GenerateSitemap);

    expect(sitemapIndexPaths($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe(['/sitemap-pages.xml']);
    $this->get('/sitemap-pages.xml')->assertOk()->assertSee('https://example.test/test', false);
});

it('splits a group exceeding the size limit into numbered parts', function (): void {
    config([
        'laravel-sitemap.entries' => [DailySitemapPostsEntry::class],
        'laravel-sitemap.max_tags_per_sitemap' => 2,
    ]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00'],
    ]);

    Bus::dispatchNow(new GenerateSitemap);

    expect(sitemapIndexPaths($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe([
        '/sitemap-posts-2026-01-01.xml',
        '/sitemap-posts-2026-01-01_1.xml',
    ]);
    $this->get('/sitemap-posts-2026-01-01.xml')->assertOk()
        ->assertSee('https://example.test/blog/1', false)->assertSee('https://example.test/blog/2', false);
    $this->get('/sitemap-posts-2026-01-01_1.xml')->assertOk()->assertSee('https://example.test/blog/3', false);
});

it('moves a url to its new group when the group changes', function (): void {
    config(['laravel-sitemap.entries' => [DailySitemapPostsEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00'],
        ['published' => true, 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00'],
    ]);
    Bus::dispatchNow(new GenerateSitemap);

    DB::table('sitemap_test_models')->where('id', 2)->update(['created_at' => '2026-01-02 09:00:00']);
    SitemapChanges::record(['posts']);
    Bus::dispatchNow(new GenerateSitemap);

    expect(sitemapIndexPaths($this->get('/sitemap.xml')->assertOk()->getContent()))->toBe([
        '/sitemap-posts-2026-01-01.xml',
        '/sitemap-posts-2026-01-02.xml',
    ]);
    $this->get('/sitemap-posts-2026-01-01.xml')->assertOk()
        ->assertSee('https://example.test/blog/1', false)->assertDontSee('https://example.test/blog/2', false);
    $this->get('/sitemap-posts-2026-01-02.xml')->assertOk()->assertSee('https://example.test/blog/2', false);
});

it('rejects group names that are not lowercase slugs', function (): void {
    config(['laravel-sitemap.entries' => [InvalidGroupSitemapEntry::class]]);
    DB::table('sitemap_test_models')->insert([
        ['published' => true, 'created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00'],
    ]);

    Bus::dispatchNow(new GenerateSitemap);
})->throws(LogicException::class, 'Posts_2026');
