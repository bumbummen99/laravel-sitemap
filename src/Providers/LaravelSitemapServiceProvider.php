<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Providers;

use Illuminate\Support\ServiceProvider;
use SkyRaptor\LaravelSitemap\Console\Commands\GenerateSitemapCommand;
use SkyRaptor\LaravelSitemap\Console\Commands\RecoverSitemapCommand;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapArtifactStates;
use SkyRaptor\LaravelSitemap\Services\SitemapEntries;
use SkyRaptor\LaravelSitemap\Support\DeferredMediaChanges;
use SkyRaptor\LaravelSitemap\Support\MediaOwners;
use SkyRaptor\LaravelSitemap\Support\ModelChangeTracking;
use SkyRaptor\LaravelSitemap\Support\SpatieMediaTracking;

class LaravelSitemapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/laravel-sitemap.php', 'laravel-sitemap');

        $this->app->singleton(LaravelSitemap::class);
        $this->app->singleton(SitemapEntries::class);
        $this->app->scoped(DeferredMediaChanges::class);
        $this->app->scoped(SitemapArtifactStates::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../routes/laravel-sitemap.php');
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'laravel-sitemap');

        ModelChangeTracking::register();

        if (MediaOwners::fromConfiguration()->owners !== []) {
            $this->app->make(SpatieMediaTracking::class)->register();
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->registerConsoleFeatures();
    }

    private function registerConsoleFeatures(): void
    {
        $this->publishes([
            __DIR__.'/../../config/laravel-sitemap.php' => config_path('laravel-sitemap.php'),
        ], ['laravel-sitemap', 'laravel-sitemap-config']);

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->commands([
            GenerateSitemapCommand::class,
            RecoverSitemapCommand::class,
        ]);
    }
}
