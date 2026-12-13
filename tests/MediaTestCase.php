<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\MediaPost;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\MediaPostsEntry;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Spatie\Sitemap\SitemapServiceProvider;

/** Three media posts listed by MediaPostsEntry by default, with Spatie Media Library on a temporary disk. */
abstract class MediaTestCase extends TestCase
{
    private ?string $mediaPath = null;

    /** @return class-string<Model>|list<class-string<Model>>|null */
    protected function mediaOwner(): string|array|null
    {
        return MediaPost::class;
    }

    /** @return list<class-string> */
    protected function sitemapEntries(): array
    {
        return [MediaPostsEntry::class];
    }

    protected function seedSitemapRecords(): void
    {
        foreach (range(1, 3) as $ignored) {
            MediaPost::query()->create();
        }
    }

    protected function getPackageProviders($app): array
    {
        return [SitemapServiceProvider::class, MediaLibraryServiceProvider::class, LaravelSitemapServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->mediaPath = $this->localSitemapPath.'-media';
        $app['config']->set('filesystems.disks.media', ['driver' => 'local', 'root' => $this->mediaPath]);
        $app['config']->set('media-library.disk_name', 'media');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('laravel-sitemap.cache_store', 'array');
        $app['config']->set('laravel-sitemap.entries', $this->sitemapEntries());
        $app['config']->set('laravel-sitemap.media_owner', $this->mediaOwner());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadSitemapMigrations();
        $this->createTestModelsTable();
        (require __DIR__.'/../vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub')->up();
        Queue::fake([GenerateSitemap::class]);

        $this->seedSitemapRecords();
        $this->app->make(DeferredCallbackCollection::class)->invoke();
        Bus::dispatchNow(new GenerateSitemap);
        MediaPostsEntry::$rendered = [];
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->mediaPath !== null) {
                (new Filesystem)->deleteDirectory($this->mediaPath);
            }
        }
    }

    /** @return list<array{page: string|null, model: string|null, model_key: string|null}> */
    protected function pendingChanges(): array
    {
        // Runs deferred work as the end of a request or job would.
        $this->app->make(DeferredCallbackCollection::class)->invoke();

        return DB::table('sitemap_changes')->whereNull('batch')->orderBy('id')->get(['page', 'model', 'model_key'])
            ->map(fn (object $change): array => (array) $change)->all();
    }

    protected function addMedia(int $post): void
    {
        MediaPost::query()->findOrFail($post)->addMediaFromString('image')->usingFileName("post-{$post}.jpg")->toMediaCollection();
    }
}
