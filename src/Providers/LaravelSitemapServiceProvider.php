<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;
use SkyRaptor\LaravelSitemap\Console\Commands\GenerateSitemapCommand;
use SkyRaptor\LaravelSitemap\Console\Commands\RecoverSitemapCommand;
use SkyRaptor\LaravelSitemap\Console\Commands\SetDeploymentTimestampCommand;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;
use SkyRaptor\LaravelSitemap\Listeners\SettingsEventSubscriber;
use SkyRaptor\LaravelSitemap\Listeners\SettingsSavedListener;
use SkyRaptor\LaravelSitemap\Observers\SitemapObserver;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Support\RevisionedSettingsCacheFactory;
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
        $this->mergeConfigFrom(__DIR__.'/../../config/laravel-sitemap.php', 'laravel-sitemap');

        $this->app->singleton(LaravelSitemap::class);
        $this->app->booting(function (): void {
            $this->registerSettingsIntegration();
        });
    }

    private function registerSettingsIntegration(): void
    {
        if (! config('laravel-sitemap.settings_integration')) {
            return;
        }

        if (! class_exists(SettingsContainer::class) || ! $this->app->getProvider(LaravelSettingsServiceProvider::class)) {
            throw new LogicException('The settings integration requires the spatie/laravel-settings service provider.');
        }

        $this->app->bind(BaseSettingsEventSubscriber::class, SettingsEventSubscriber::class);
        $this->app->bind(SettingsCacheFactory::class, fn () => new RevisionedSettingsCacheFactory(config('settings')));
        $this->app->make(SettingsContainer::class)->registerBindings();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../routes/laravel-sitemap.php');

        $this->registerSettingsListener();
        $this->registerConfiguredModelObservers();

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->registerConsoleFeatures();
    }

    private function registerSettingsListener(): void
    {
        if (config('laravel-sitemap.settings_integration')) {
            Event::listen(SettingsSaved::class, [SettingsSavedListener::class, 'handle']);
        }
    }

    private function registerConfiguredModelObservers(): void
    {
        if (config('laravel-sitemap.entries') === []) {
            return;
        }

        $models = [];

        foreach ($this->app->make(LaravelSitemap::class)->entries() as $entry) {
            foreach ($entry::TRACKED_MODELS as $model) {
                $models[$model] = true;
            }

            $this->validateTrackedSettings($entry);
        }

        foreach (array_keys($models) as $model) {
            $model::observe(SitemapObserver::class);
        }
    }

    private function validateTrackedSettings(SitemapEntrySource $entry): void
    {
        $integrationEnabled = config('laravel-sitemap.settings_integration');

        if ($entry::TRACKED_SETTINGS !== [] && ! $integrationEnabled) {
            throw new LogicException('Enable the settings integration to track settings.');
        }

        if (! $integrationEnabled) {
            return;
        }

        foreach ($entry::TRACKED_SETTINGS as $settings) {
            if (! is_a($settings, TrackedSettings::class, true)) {
                throw new LogicException("Tracked settings {$settings} must implement ".TrackedSettings::class.'.');
            }
        }
    }

    private function registerConsoleFeatures(): void
    {
        $this->publishes([
            __DIR__.'/../../config/laravel-sitemap.php' => config_path('laravel-sitemap.php'),
        ], ['laravel-sitemap', 'laravel-sitemap-config']);

        $this->publishesMigrations([
            __DIR__.'/../../database/migrations' => database_path('migrations'),
        ], ['laravel-sitemap', 'laravel-sitemap-migrations']);

        $this->commands([
            GenerateSitemapCommand::class,
            RecoverSitemapCommand::class,
            SetDeploymentTimestampCommand::class,
        ]);
    }
}
