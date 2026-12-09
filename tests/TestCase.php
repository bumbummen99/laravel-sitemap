<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use Spatie\Sitemap\SitemapServiceProvider;

abstract class TestCase extends Orchestra
{
    protected string $localSitemapPath;

    protected function defineEnvironment($app): void
    {
        // Testbench's default queue is sync; most tests exercise the queued workflow explicitly.
        $app['config']->set('laravel-sitemap.generation', 'queue');

        // Isolate each test's local copies: snapshot revisions and publications restart with the database.
        $this->localSitemapPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'laravel-sitemap-'.bin2hex(random_bytes(8));
        $app['config']->set('laravel-sitemap.local_copy.path', $this->localSitemapPath);

        if (getenv('SITEMAP_TEST_MYSQL') === '1') {
            $app['config']->set('database.connections.testing', $app['config']->get('database.connections.mysql'));
            $app['config']->set('database.default', 'testing');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('SITEMAP_TEST_MYSQL') === '1') {
            DB::connection('testing')->getSchemaBuilder()->dropAllTables();
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->localSitemapPath);

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            SitemapServiceProvider::class,
            LaravelSitemapServiceProvider::class,
        ];
    }

    protected function loadSitemapMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function createTestModelsTable(): void
    {
        Schema::create('sitemap_test_models', function (Blueprint $table): void {
            $table->id();
            $table->boolean('published')->default(true);
            $table->timestamps();
        });
    }
}
