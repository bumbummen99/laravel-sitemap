<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;
use SkyRaptor\LaravelSitemap\Console\Commands\GenerateSitemapCommand;
use SkyRaptor\LaravelSitemap\Console\Commands\RecoverSitemapCommand;
use SkyRaptor\LaravelSitemap\Console\Commands\SetDeploymentTimestampCommand;
use SkyRaptor\LaravelSitemap\Settings\RevisionedSettingsCacheFactory;
use SkyRaptor\LaravelSitemap\Settings\SettingsEventSubscriber;
use SkyRaptor\LaravelSitemap\Settings\SettingsObserver;
use SkyRaptor\LaravelSitemap\Settings\TrackedSettings;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;
use Spatie\LaravelSettings\SettingsContainer;
use Spatie\LaravelSettings\SettingsEventSubscriber as BaseSettingsEventSubscriber;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

class LaravelSitemapServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laravel-sitemap.php', 'laravel-sitemap');

        $this->app->singleton(LaravelSitemap::class);

        $this->app->booting(function (): void {
            if (! config('laravel-sitemap.settings_integration')) {
                return;
            }

            if (! class_exists(SettingsContainer::class) || ! $this->app->getProvider(LaravelSettingsServiceProvider::class)) {
                throw new LogicException('The settings integration requires the spatie/laravel-settings service provider.');
            }

            $this->app->bind(BaseSettingsEventSubscriber::class, SettingsEventSubscriber::class);
            $this->app->bind(SettingsCacheFactory::class, fn () => new RevisionedSettingsCacheFactory(config('settings')));
            $this->app->make(SettingsContainer::class)->registerBindings();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/laravel-sitemap.php');

        if (config('laravel-sitemap.settings_integration')) {
            Event::listen(SettingsSaved::class, [SettingsObserver::class, 'saved']);
        }

        if (config('laravel-sitemap.entries') !== []) {
            $models = [];

            foreach ($this->app->make(LaravelSitemap::class)->entries() as $entry) {
                foreach ($entry::TRACKED_MODELS as $model) {
                    $models[$model] = true;
                }

                if ($entry::TRACKED_SETTINGS !== [] && ! config('laravel-sitemap.settings_integration')) {
                    throw new LogicException('Enable the settings integration to track settings.');
                }

                if (config('laravel-sitemap.settings_integration')) {
                    foreach ($entry::TRACKED_SETTINGS as $settings) {
                        if (! is_a($settings, TrackedSettings::class, true)) {
                            throw new LogicException("Tracked settings {$settings} must implement ".TrackedSettings::class.'.');
                        }
                    }
                }
            }

            foreach (array_keys($models) as $model) {
                $model::observe(SitemapObserver::class);
            }
        }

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
            GenerateSitemapCommand::class,
            RecoverSitemapCommand::class,
            SetDeploymentTimestampCommand::class,
        ]);
    }
}
