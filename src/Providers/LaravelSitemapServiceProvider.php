<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges;
use SkyRaptor\LaravelSitemap\Console\Commands\GenerateSitemapCommand;
use SkyRaptor\LaravelSitemap\Console\Commands\RecoverSitemapCommand;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Support\DeferredMediaChanges;
use SkyRaptor\LaravelSitemap\Support\RevisionedSettingsCacheFactory;
use SkyRaptor\LaravelSitemap\Support\SpatieMediaTracking;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;
use Spatie\LaravelSettings\SettingsContainer;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

class LaravelSitemapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/laravel-sitemap.php', 'laravel-sitemap');

        $this->app->singleton(LaravelSitemap::class);
        $this->app->scoped(DeferredMediaChanges::class);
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

        $factory = $this->app->make(SettingsCacheFactory::class);

        foreach ($factory->all() as $cache) {
            if ($cache->isEnabled()) {
                $this->registerRevisionedSettingsCache();

                return;
            }
        }
    }

    private function registerRevisionedSettingsCache(): void
    {
        $this->app->bind(SettingsCacheFactory::class, fn () => new RevisionedSettingsCacheFactory(config('settings')));
        // Spatie registers its scoped settings bindings with the factory from register().
        $this->app->make(SettingsContainer::class)->registerBindings();
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../routes/laravel-sitemap.php');
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'laravel-sitemap');

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: *", static function (string $name, array $payload) use ($event): void {
                $model = $payload[0] ?? null;

                if (! $model instanceof Model) {
                    return;
                }

                $pages = app(LaravelSitemap::class)->pagesForModel($model, $event);

                // Preserve the transactional trait's behavior for operations it does not wrap.
                if ($pages === [] || (in_array(TracksSitemapChanges::class, class_uses_recursive($model), true)
                    && $model->getConnection()->transactionLevel() === 0)) {
                    return;
                }

                SitemapChanges::recordModel($pages, $model);
            });
        }

        if (config('laravel-sitemap.media_owner') !== null) {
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

        $migrations = __DIR__.'/../../database/migrations';

        if (config('laravel-sitemap.load_migrations')) {
            $this->loadMigrationsFrom($migrations);
        } else {
            $this->publishesMigrations([
                $migrations => database_path('migrations'),
            ], ['laravel-sitemap', 'laravel-sitemap-migrations']);
        }

        $this->commands([
            GenerateSitemapCommand::class,
            RecoverSitemapCommand::class,
        ]);
    }
}
