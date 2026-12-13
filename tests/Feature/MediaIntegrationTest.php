<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\ChangeStrategies\MediaChanges;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;
use SkyRaptor\LaravelSitemap\Facades\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\MediaPost;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\MediaPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\MediaProject;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\MediaTestCase;

class MediaIntegrationTest extends MediaTestCase
{
    protected function mediaOwner(): string|array|null
    {
        return match ($this->name()) {
            'test_media_changes_are_ignored_without_a_media_owner' => null,
            'test_each_media_owner_routes_changes_to_its_own_model' => [MediaPost::class, MediaProject::class],
            default => MediaPost::class,
        };
    }

    public function test_added_media_re_renders_only_the_owning_model(): void
    {
        $this->addMedia(2);

        $this->assertSame([['page' => 'posts', 'model' => MediaPost::class, 'model_key' => '2']], $this->pendingChanges());

        Bus::dispatchNow(new GenerateSitemap);

        $this->assertSame([['2']], MediaPostsEntry::$rendered);
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/media/post-2.jpg', false);
    }

    public function test_deleted_media_re_renders_only_the_owning_model(): void
    {
        $this->addMedia(3);
        $this->pendingChanges();
        Bus::dispatchNow(new GenerateSitemap);
        MediaPostsEntry::$rendered = [];

        MediaPost::query()->findOrFail(3)->clearMediaCollection();
        $this->assertSame([['page' => 'posts', 'model' => MediaPost::class, 'model_key' => '3']], $this->pendingChanges());
        Bus::dispatchNow(new GenerateSitemap);

        $this->assertSame([['3']], MediaPostsEntry::$rendered);
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('post-3.jpg', false);
    }

    public function test_a_rolled_back_media_upload_records_nothing(): void
    {
        DB::beginTransaction();

        try {
            $this->addMedia(1);
        } finally {
            DB::rollBack();
        }

        $this->assertSame([], $this->pendingChanges());
    }

    public function test_pages_using_media_are_found_without_recording_owner_saves_twice(): void
    {
        $gallery = new class extends SitemapTestEntry
        {
            public function modificationPage(): ?string
            {
                return 'gallery';
            }

            public function changeStrategies(): array
            {
                return [new MediaChanges(MediaPost::class, static fn (array $keys): bool => in_array('1', array_map(strval(...), $keys), true))];
            }
        };
        $this->app->instance($gallery::class, $gallery);
        config(['laravel-sitemap.entries' => [MediaPostsEntry::class, $gallery::class]]);

        $this->travel(1)->minute();
        MediaPost::query()->findOrFail(1)->touch();

        $this->assertEqualsCanonicalizing([
            ['page' => 'posts', 'model' => MediaPost::class, 'model_key' => '1'],
            ['page' => 'gallery', 'model' => null, 'model_key' => null],
        ], $this->pendingChanges());
    }

    public function test_media_changes_are_ignored_without_a_media_owner(): void
    {
        $this->addMedia(2);

        $this->assertSame([], $this->pendingChanges());
    }

    public function test_moving_media_to_another_owner_re_renders_both_owners(): void
    {
        $this->addMedia(1);
        $this->pendingChanges();
        Bus::dispatchNow(new GenerateSitemap);

        MediaPost::query()->findOrFail(1)->getFirstMedia()?->update(['model_id' => 2]);

        $this->assertEqualsCanonicalizing([
            ['page' => 'posts', 'model' => MediaPost::class, 'model_key' => '1'],
            ['page' => 'posts', 'model' => MediaPost::class, 'model_key' => '2'],
        ], $this->pendingChanges());
    }

    public function test_each_media_owner_routes_changes_to_its_own_model(): void
    {
        $projects = new class extends EloquentSitemapEntry
        {
            public function modificationPage(): ?string
            {
                return 'projects';
            }

            public function changeStrategies(): array
            {
                return [new EloquentModelChanges([MediaProject::class])];
            }

            /** @return Builder<MediaProject> */
            protected function query(): Builder
            {
                return MediaProject::query();
            }
        };
        $projectGallery = new class extends SitemapTestEntry
        {
            public function modificationPage(): ?string
            {
                return 'project-gallery';
            }

            public function changeStrategies(): array
            {
                return [new MediaChanges(MediaProject::class)];
            }
        };
        $this->app->instance($projects::class, $projects);
        $this->app->instance($projectGallery::class, $projectGallery);
        config(['laravel-sitemap.entries' => [MediaPostsEntry::class, $projects::class, $projectGallery::class]]);

        $this->addMedia(1);
        $this->assertSame([['page' => 'posts', 'model' => MediaPost::class, 'model_key' => '1']], $this->pendingChanges());
        DB::table('sitemap_changes')->delete();

        MediaProject::query()->findOrFail(2)->addMediaFromString('image')->usingFileName('project-2.jpg')->toMediaCollection();

        $this->assertEqualsCanonicalizing([
            ['page' => 'projects', 'model' => MediaProject::class, 'model_key' => '2'],
            ['page' => 'project-gallery', 'model' => null, 'model_key' => null],
        ], $this->pendingChanges());

        $this->expectException(LogicException::class);
        LaravelSitemap::mediaChanged(1);
    }
}
