<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Support\PageCache;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use SkyRaptor\LaravelSitemap\Tests\TestCase;

class ProviderIntegrationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-sitemap.entries', [SitemapPostsEntry::class]);
        $app['config']->set('laravel-sitemap.cache_store', 'array');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadSitemapMigrations();
        $this->createTestModelsTable();
    }

    public function test_saving_and_deleting_a_tracked_model_refreshes_the_sitemap(): void
    {
        Queue::fake([GenerateSitemap::class]);

        $model = SitemapTestModel::query()->create(['published' => true]);
        $url = 'https://example.test/blog/'.$model->getKey();
        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        $this->get('/sitemap.xml')->assertOk()->assertSee($url, false);

        Queue::fake([GenerateSitemap::class]);
        $model->delete();
        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        $this->get('/sitemap.xml')->assertOk()->assertDontSee($url, false);
    }

    public function test_a_tracked_model_subclass_refreshes_the_sitemap(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $model = (new class extends SitemapTestModel {})->newQuery()->create(['published' => true]);

        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/blog/'.$model->getKey(), false);
    }

    public function test_model_writes_need_no_sitemap_configuration(): void
    {
        config(['laravel-sitemap.entries' => []]);
        Queue::fake([GenerateSitemap::class]);

        $model = SitemapTestModel::query()->create(['published' => true]);

        $this->assertTrue($model->exists);
        Queue::assertNotPushed(GenerateSitemap::class);
        expect(fn () => Bus::dispatchNow(new GenerateSitemap))
            ->toThrow(LogicException::class, 'Configure at least one sitemap entry.');
    }

    public function test_model_counters_only_request_a_rebuild_within_a_transaction(): void
    {
        $model = SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create(['published' => false]));
        Queue::fake([GenerateSitemap::class]);

        $model->increment('published');
        Queue::assertNotPushed(GenerateSitemap::class);

        DB::transaction(function () use ($model): void {
            $model->decrement('published');
            Queue::assertNotPushed(GenerateSitemap::class);
        });

        Queue::assertPushed(GenerateSitemap::class);
    }

    #[DataProvider('priorWrites')]
    public function test_saving_an_unchanged_model_does_not_invalidate_the_sitemap(bool $update): void
    {
        Queue::fake([GenerateSitemap::class]);

        if ($update) {
            $created = SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create(['published' => false]));
            $model = SitemapTestModel::query()->findOrFail($created->getKey());
            $model->update(['published' => true]);
        } else {
            $model = SitemapTestModel::query()->create(['published' => true]);
        }

        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());
        PageCache::remember('posts', 'posts-page', ['pages'], fn () => 'published');

        Queue::fake([GenerateSitemap::class]);
        $model->save();

        $this->assertSame('published', PageCache::remember('posts', 'posts-page', ['pages'], fn () => 'invalidated'));
        $this->artisan('sitemap:recover')->assertSuccessful();
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    /** @return array<string, array{bool}> */
    public static function priorWrites(): array
    {
        return ['after creation' => [false], 'after update' => [true]];
    }

    #[DataProvider('modelOperations')]
    public function test_a_later_model_listener_failure_rolls_back_the_change(bool $delete): void
    {
        $model = SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create(['published' => true]));
        Bus::dispatchNow(new GenerateSitemap);
        Queue::fake([GenerateSitemap::class]);
        PageCache::remember('posts', 'posts-page', ['pages'], fn () => 'before');

        $fail = static function (): never {
            throw new RuntimeException('Model change failed.');
        };

        if ($delete) {
            SitemapTestModel::deleted($fail);
            $change = fn () => $model->delete();
        } else {
            SitemapTestModel::saved($fail);
            $change = fn () => $model->update(['published' => false]);
        }

        expect($change)->toThrow(RuntimeException::class, 'Model change failed.');

        $this->assertTrue(SitemapTestModel::query()->whereKey($model->getKey())->where('published', true)->exists());
        $this->assertSame('before', PageCache::remember('posts', 'posts-page', ['pages'], fn () => 'after'));
        $this->artisan('sitemap:recover')->assertSuccessful();
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    /** @return array<string, array{bool}> */
    public static function modelOperations(): array
    {
        return ['save' => [false], 'delete' => [true]];
    }
}
