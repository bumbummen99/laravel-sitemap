<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use Spatie\Sitemap\SitemapServiceProvider;

abstract class TestCase extends Orchestra
{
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
