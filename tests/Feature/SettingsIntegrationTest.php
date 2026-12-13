<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Cache\Events\WritingKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\FixtureSettings;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SettingsEntry;
use SkyRaptor\LaravelSitemap\Tests\TestCase;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;
use Spatie\LaravelSettings\Models\SettingsProperty;
use Spatie\LaravelSettings\SettingsContainer;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Spatie\Sitemap\SitemapServiceProvider;

class SettingsIntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [SitemapServiceProvider::class, LaravelSettingsServiceProvider::class, LaravelSitemapServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $settings = require __DIR__.'/../../vendor/spatie/laravel-settings/config/settings.php';
        $settings['settings'] = [FixtureSettings::class];
        $settings['auto_discover_settings'] = [];
        $settings['cache']['enabled'] = true;
        $settings['cache']['store'] = 'array';
        $app['config']->set('settings', $settings);
        $app->make(SettingsContainer::class)->clearCache();
        $app['config']->set('cache.default', 'array');
        $app['config']->set('laravel-sitemap', [
            'entries' => [SettingsEntry::class],
            'generation' => 'queue',
            'cache_store' => 'array',
            'disk' => 'sitemap-test',
            'local_copy_path' => $this->localSitemapPath,
            'settings_integration' => true,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadSitemapMigrations();
        $this->createSettingsTable();
    }

    private function createSettingsTable(?string $connection = null): void
    {
        $database = DB::connection($connection);
        $database->getSchemaBuilder()->create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->text('payload');
            $table->timestamps();
            $table->unique(['group', 'name']);
        });
        $database->table('settings')->insert(['group' => 'fixture', 'name' => 'title', 'payload' => '"old"']);
    }

    public function test_a_rollback_does_not_cache_or_record_uncommitted_settings(): void
    {
        Queue::fake([GenerateSitemap::class]);
        Bus::dispatchNow(new GenerateSitemap);
        $cache = app(SettingsCacheFactory::class)->build();
        $settings = app(FixtureSettings::class);
        $this->assertSame('old', $settings->title);

        DB::beginTransaction();

        try {
            $settings->title = 'uncommitted';
            $settings->save();
        } finally {
            DB::rollBack();
        }

        $this->assertSame('old', $cache->get(FixtureSettings::class)?->title);
        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('old', app(FixtureSettings::class)->title);
        $this->artisan('sitemap:recover')->assertSuccessful();
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    public function test_committed_settings_invalidate_stale_cached_values(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $cache = app(SettingsCacheFactory::class)->build();
        $old = app(FixtureSettings::class);
        $this->assertSame('old', $old->title);
        $this->assertSame('old', $cache->get(FixtureSettings::class)?->title);
        $writer = new FixtureSettings;
        $writer->title = 'new';
        $writer->save();

        $cache->put($old);
        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);
        Queue::assertPushed(GenerateSitemap::class);
    }

    public function test_saving_tracked_settings_records_changes_when_spatie_save_events_are_muted(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $this->assertSame('old', app(FixtureSettings::class)->title);
        Event::fake([SettingsSaved::class]);

        $writer = new FixtureSettings;
        $writer->title = 'new';
        $writer->save();

        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);
        Queue::assertPushed(GenerateSitemap::class);
    }

    public function test_tracked_settings_reject_a_property_model_on_a_separate_connection(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $model = new class extends SettingsProperty
        {
            protected $connection = 'other_settings';
        };
        config([
            'database.connections.other_settings' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'settings.repositories.database.model' => $model::class,
        ]);
        $this->createSettingsTable('other_settings');

        $writer = new FixtureSettings;
        $writer->title = 'new';

        expect(fn () => $writer->save())->toThrow(LogicException::class, 'Tracked settings must use the default database connection.');
        $this->assertSame('"old"', DB::connection('other_settings')->table('settings')->value('payload'));
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    public function test_saving_tracked_settings_does_not_depend_on_a_cache_write(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $settings = app(FixtureSettings::class);
        $this->assertSame('old', $settings->title);
        Event::listen(WritingKey::class, static function (WritingKey $event): void {
            if (str_starts_with($event->key, 'settings.')) {
                throw new RuntimeException('Settings cache cannot accept writes.');
            }
        });

        try {
            $settings->title = 'new';
            $settings->save();
        } finally {
            Event::forget(WritingKey::class);
        }

        Queue::assertPushed(GenerateSitemap::class);
        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);
        $this->assertSame('new', app(SettingsCacheFactory::class)->build()->get(FixtureSettings::class)?->title);
    }

    public function test_lost_dispatch_does_not_make_old_settings_cache_valid(): void
    {
        Bus::dispatchNow(new GenerateSitemap);
        $cache = app(SettingsCacheFactory::class)->build();
        $settings = app(FixtureSettings::class);
        $this->assertSame('old', $settings->title);
        $this->assertSame('old', $cache->get(FixtureSettings::class)?->title);
        config(['queue.default' => 'unavailable']);

        $writer = new FixtureSettings;
        $writer->title = 'new';
        expect(fn () => $writer->save())->toThrow(InvalidArgumentException::class, '[unavailable]');

        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);

        Queue::fake([GenerateSitemap::class]);

        // A failed dispatch can leave Laravel's unique-job lock until it expires.
        $this->travel((new GenerateSitemap)->uniqueFor() + 1)->seconds();

        $this->artisan('sitemap:recover')->assertSuccessful();
        Queue::assertPushed(GenerateSitemap::class);
    }

    public function test_page_names_with_separators_do_not_allow_stale_settings(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $firstPage = new class extends SettingsEntry
        {
            public function modificationPage(): ?string
            {
                return 'a';
            }
        };
        $secondPage = new class extends SettingsEntry
        {
            public function modificationPage(): ?string
            {
                return 'b';
            }
        };
        config(['laravel-sitemap.entries' => [$firstPage::class, $secondPage::class]]);
        SitemapChanges::record(['a', 'b']);
        SitemapChanges::record(['b']);
        $stale = app(FixtureSettings::class);
        $this->assertSame('old', $stale->title);

        $combinedPage = new class extends SettingsEntry
        {
            public function modificationPage(): ?string
            {
                return 'a:1|b';
            }
        };
        config(['laravel-sitemap.entries' => [$combinedPage::class]]);
        SitemapChanges::record(['a:1|b']);
        $writer = new FixtureSettings;
        $writer->title = 'new';
        $writer->save();

        app(SettingsCacheFactory::class)->build()->put($stale);
        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);
    }
}
