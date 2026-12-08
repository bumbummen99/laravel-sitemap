<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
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
