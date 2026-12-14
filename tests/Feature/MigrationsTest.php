<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use SkyRaptor\LaravelSitemap\Tests\TestCase;

class MigrationsTest extends TestCase
{
    #[DefineEnvironment('withLegacyMigrationSettingDisabled')]
    public function test_migrations_load_and_are_not_published_when_the_legacy_setting_is_disabled(): void
    {
        $this->artisan('migrate')->assertSuccessful();

        $this->assertTrue(Schema::hasTable('sitemap_deployment'));
        $this->assertSame([], ServiceProvider::pathsToPublish(LaravelSitemapServiceProvider::class, 'laravel-sitemap-migrations'));
    }

    /** @param  Application  $app */
    protected function withLegacyMigrationSettingDisabled($app): void
    {
        $app['config']->set('laravel-sitemap.load_migrations', false);
    }
}
