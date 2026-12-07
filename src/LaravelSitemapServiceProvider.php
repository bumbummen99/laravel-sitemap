<?php

declare(strict_types=1);

namespace LaravelSitemap\LaravelSitemap;

use Illuminate\Support\ServiceProvider;
use LaravelSitemap\LaravelSitemap\Console\Commands\LaravelSitemapCommand;

class LaravelSitemapServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laravel-sitemap.php', 'laravel-sitemap');

        $this->app->singleton(LaravelSitemap::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/laravel-sitemap.php');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/laravel-sitemap.php' => config_path('laravel-sitemap.php'),
        ], ['laravel-sitemap', 'laravel-sitemap-config']);

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], ['laravel-sitemap', 'laravel-sitemap-migrations']);

        $this->commands([
            LaravelSitemapCommand::class,
        ]);
    }
}
