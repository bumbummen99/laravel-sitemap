<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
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

    public function test_the_provider_observes_configured_models(): void
    {
        (require __DIR__.'/../../database/migrations/2026_01_01_000000_create_sitemap_tables.php')->up();
        (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_sitemap_entry_results.php')->up();
        Schema::create('sitemap_test_models', function (Blueprint $table): void {
            $table->id();
            $table->boolean('published')->default(true);
            $table->timestamps();
        });
        Queue::fake([GenerateSitemap::class]);

        SitemapTestModel::query()->create();

        $this->assertDatabaseHas('sitemap_page_modifications', ['page' => 'posts']);
        Queue::assertPushed(GenerateSitemap::class);
    }
}
