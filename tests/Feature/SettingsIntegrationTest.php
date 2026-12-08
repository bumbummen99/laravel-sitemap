<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use SkyRaptor\LaravelSitemap\Support\RevisionedSettingsCache;
use SkyRaptor\LaravelSitemap\Support\TrackedSettingsRevision;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\FixtureSettings;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SettingsEntry;
use SkyRaptor\LaravelSitemap\Tests\TestCase;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;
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
        $settings = require __DIR__.'/../../vendor/spatie/laravel-settings/config/settings.php';
        $settings['settings'] = [FixtureSettings::class];
        $settings['auto_discover_settings'] = [];
        $settings['cache']['enabled'] = true;
        $settings['cache']['store'] = 'array';
        $app['config']->set('settings', $settings);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('laravel-sitemap', [
            'entries' => [SettingsEntry::class],
            'cache_store' => 'array',
            'settings_integration' => true,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        (require __DIR__.'/../../database/migrations/2026_01_01_000000_create_sitemap_tables.php')->up();
        (require __DIR__.'/../../database/migrations/2026_01_01_000001_create_sitemap_entry_results.php')->up();
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('group');
            $table->string('name');
            $table->boolean('locked')->default(false);
            $table->text('payload');
            $table->timestamps();
            $table->unique(['group', 'name']);
        });
        DB::table('settings')->insert(['group' => 'fixture', 'name' => 'title', 'payload' => '"old"']);
    }

    public function test_a_rollback_does_not_cache_or_record_uncommitted_settings(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $cache = app(SettingsCacheFactory::class)->build();
        $settings = app(FixtureSettings::class);
        $this->assertSame('old', $settings->title);
        $this->assertInstanceOf(RevisionedSettingsCache::class, $cache);

        DB::beginTransaction();
        $settings->title = 'uncommitted';
        $settings->save();
        DB::rollBack();

        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('old', app(FixtureSettings::class)->title);
        $this->assertDatabaseMissing('sitemap_page_modifications', ['page' => 'settings-page']);
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    public function test_committed_settings_invalidate_stale_cached_values(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $cache = app(SettingsCacheFactory::class)->build();
        $old = app(FixtureSettings::class);
        $this->assertSame('old', $old->title);
        $writer = new FixtureSettings;
        $writer->title = 'new';
        $writer->save();

        $cache->put($old);
        $this->assertNull($cache->get(FixtureSettings::class));
        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);
        $this->assertDatabaseHas('sitemap_page_modifications', ['page' => 'settings-page']);
        Queue::assertPushed(GenerateSitemap::class);
    }

    public function test_lost_dispatch_does_not_make_old_settings_cache_valid(): void
    {
        $cache = app(SettingsCacheFactory::class)->build();
        $settings = app(FixtureSettings::class);
        $this->assertSame('old', $settings->title);
        $this->mock(QueueFactory::class, function (MockInterface $mock): void {
            $mock->shouldReceive('connection')->once()->andThrow(new RuntimeException('Queue unavailable'));
        });

        try {
            $settings->title = 'new';
            $settings->save();
            $this->fail('Dispatch should fail after commit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('settings', ['group' => 'fixture', 'name' => 'title', 'payload' => '"new"']);
        $this->assertDatabaseHas('sitemap_rebuilds', ['id' => 1, 'requested_version' => 1, 'completed_version' => 0]);
        $this->assertNull($cache->get(FixtureSettings::class));
        $this->app->forgetInstance(FixtureSettings::class);
        $this->assertSame('new', app(FixtureSettings::class)->title);
    }

    public function test_page_names_cannot_collide_in_a_settings_revision(): void
    {
        $firstPage = new class extends SettingsEntry
        {
            public const ?string MODIFICATION_PAGE = 'a';
        };
        $secondPage = new class extends SettingsEntry
        {
            public const ?string MODIFICATION_PAGE = 'b';
        };
        DB::table('sitemap_page_modifications')->insert([
            ['page' => 'a', 'cache_version' => 1],
            ['page' => 'b', 'cache_version' => 2],
        ]);
        config(['laravel-sitemap.entries' => [$firstPage::class, $secondPage::class]]);

        $multiplePagesRevision = TrackedSettingsRevision::for(FixtureSettings::class);

        $combinedPage = new class extends SettingsEntry
        {
            public const ?string MODIFICATION_PAGE = 'a:1|b';
        };
        DB::table('sitemap_page_modifications')->insert([
            'page' => 'a:1|b',
            'cache_version' => 2,
        ]);
        config(['laravel-sitemap.entries' => [$combinedPage::class]]);

        expect(TrackedSettingsRevision::for(FixtureSettings::class))->not->toBe($multiplePagesRevision);
    }
}
