<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Contracts\RelatedModelUsageIndex;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Facades\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\RelatedOwner;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\TrackedFilamentReorderPage;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\UntrackedRelatedOwner;
use SkyRaptor\LaravelSitemap\Tests\TestCase;

class ProviderIntegrationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-sitemap.entries', [SitemapPostsEntry::class]);
        $app['config']->set('laravel-sitemap.cache_store', 'array');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadSitemapMigrations();
        $this->createTestModelsTable();
    }

    public function test_saving_and_deleting_a_tracked_model_refreshes_the_sitemap(): void
    {
        Queue::fake([GenerateSitemap::class]);

        $model = SitemapTestModel::query()->create(['published' => true]);
        $url = 'https://example.test/blog/'.$model->getKey();
        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        $this->get('/sitemap.xml')->assertOk()->assertSee($url, false);

        Queue::fake([GenerateSitemap::class]);
        $model->delete();
        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        $this->get('/sitemap.xml')->assertOk()->assertDontSee($url, false);
    }

    public function test_a_tracked_model_subclass_refreshes_the_sitemap(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $model = (new class extends SitemapTestModel {})->newQuery()->create(['published' => true]);

        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/blog/'.$model->getKey(), false);
    }

    public function test_shared_models_are_automatically_tracked_and_can_be_invalidated_by_class(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $model = new class extends Model
        {
            protected $table = 'sitemap_test_models';

            protected $guarded = [];
        };
        $entry = new class extends SitemapEntry
        {
            public function modificationPage(): string
            {
                return 'landing';
            }

            public function getUrl(): string
            {
                return 'https://example.test/';
            }
        };
        config([
            'laravel-sitemap.entries' => [$entry::class, SitemapPostsEntry::class],
            'laravel-sitemap.shared.models' => [$model::class],
        ]);

        DB::beginTransaction();
        $model->newQuery()->create(['published' => false]);
        $this->assertDatabaseHas('sitemap_changes', ['page' => 'landing']);
        Queue::assertNothingPushed();
        DB::rollBack();
        $this->assertDatabaseCount('sitemap_changes', 0);

        $saved = $model->newQuery()->create(['published' => true]);
        $this->assertDatabaseHas('sitemap_changes', ['page' => 'landing', 'model_key' => (string) $saved->getKey()]);

        DB::transaction(function () use ($model, $saved): void {
            $model->newQuery()->whereKey($saved->getKey())->update(['published' => false]);
            LaravelSitemap::modelsChanged($model::class, [$saved->getKey()]);
        });

        $this->assertDatabaseCount('sitemap_changes', 2);
        $this->assertDatabaseMissing('sitemap_changes', ['page' => 'posts']);
        Queue::assertPushed(GenerateSitemap::class);
    }

    public function test_an_entry_may_also_list_a_shared_model_itself(): void
    {
        Queue::fake([GenerateSitemap::class]);
        config([
            'laravel-sitemap.entries' => [SitemapTestEntry::class],
            'laravel-sitemap.shared.models' => [SitemapTestModel::class],
        ]);

        $saved = SitemapTestModel::query()->create(['published' => true]);

        $this->assertSame(
            [['page' => 'test', 'model' => SitemapTestModel::class, 'model_key' => (string) $saved->getKey()]],
            DB::table('sitemap_changes')->get(['page', 'model', 'model_key'])->map(fn (object $change): array => (array) $change)->all(),
        );
    }

    public function test_filament_reordering_records_the_reordered_models(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $first = SitemapTestModel::query()->createQuietly();
        $second = SitemapTestModel::query()->createQuietly();

        (new TrackedFilamentReorderPage)->reorderTable([$second->getKey(), $first->getKey()]);

        $this->assertDatabaseHas('sitemap_changes', ['page' => 'posts', 'model_key' => (string) $first->getKey()]);
        $this->assertDatabaseHas('sitemap_changes', ['page' => 'posts', 'model_key' => (string) $second->getKey()]);
        Queue::assertPushed(GenerateSitemap::class);
    }

    public function test_filament_reordering_by_duplicate_pivot_records_invalidates_the_whole_model(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $model = SitemapTestModel::query()->createQuietly();
        $relationship = $model->belongsToMany(SitemapTestModel::class, 'sitemap_test_pivots', 'parent_id', 'child_id');

        (new TrackedFilamentReorderPage(relationship: $relationship, duplicates: true))->reorderTable([99]);

        $this->assertDatabaseHas('sitemap_changes', ['page' => 'posts', 'model_key' => null]);
        $this->assertDatabaseMissing('sitemap_changes', ['model_key' => '99']);
    }

    public function test_filament_reordering_rolls_back_if_sitemap_tracking_fails(): void
    {
        $model = SitemapTestModel::query()->createQuietly(['published' => true]);
        Schema::drop('sitemap_changes');

        try {
            (new TrackedFilamentReorderPage)->reorderTable([$model->getKey()]);
            $this->fail('Reordering should fail when sitemap tracking is unavailable.');
        } catch (QueryException) {
            $this->assertDatabaseHas('sitemap_test_models', ['id' => $model->getKey(), 'published' => true]);
        }
    }

    public function test_filament_reordering_is_ignored_when_the_table_is_not_reorderable(): void
    {
        $model = SitemapTestModel::query()->createQuietly(['published' => true]);

        (new TrackedFilamentReorderPage(reorderable: false))->reorderTable([$model->getKey()]);

        $this->assertDatabaseHas('sitemap_test_models', ['id' => $model->getKey(), 'published' => true]);
        $this->assertDatabaseCount('sitemap_changes', 0);
    }

    public function test_a_related_change_refreshes_the_records_a_related_model_usage_index_finds(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $index = new class implements RelatedModelUsageIndex
        {
            /** @var list<array{string, list<int|string>}> */
            public array $lookups = [];

            public function recordsShowing(string $owner, array $keys): array
            {
                $this->lookups[] = [$owner, $keys];

                return [SitemapTestModel::class => [7]];
            }
        };
        $this->app->instance('test.related-usage-index', $index);
        $this->app->tag(['test.related-usage-index'], RelatedModelUsageIndex::class);

        LaravelSitemap::relatedChanged(RelatedOwner::class, [3]);

        $this->assertSame([[RelatedOwner::class, [3]]], $index->lookups);
        $this->assertDatabaseHas('sitemap_changes', ['page' => 'posts', 'model' => SitemapTestModel::class, 'model_key' => '7']);
    }

    public function test_entries_ignoring_related_updates_are_not_refreshed_by_related_data_their_records_show(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $listing = new class extends SitemapEntry
        {
            public function modificationPage(): string
            {
                return 'listing';
            }

            public function getUrl(): string
            {
                return 'https://example.test/listing';
            }

            public function changeStrategies(): array
            {
                return [new EloquentModelChanges([SitemapTestModel::class], relatedUpdates: false)];
            }
        };
        config(['laravel-sitemap.entries' => [SitemapPostsEntry::class, $listing::class]]);
        $this->app->instance('test.related-usage-index', new class implements RelatedModelUsageIndex
        {
            public function recordsShowing(string $owner, array $keys): array
            {
                return [SitemapTestModel::class => [7]];
            }
        });
        $this->app->tag(['test.related-usage-index'], RelatedModelUsageIndex::class);

        LaravelSitemap::relatedChanged(RelatedOwner::class, [3]);

        $this->assertDatabaseHas('sitemap_changes', ['page' => 'posts', 'model_key' => '7']);
        $this->assertDatabaseMissing('sitemap_changes', ['page' => 'listing']);

        $model = SitemapTestModel::query()->createQuietly(['published' => false]);
        $model->update(['published' => true]);

        $this->assertDatabaseHas('sitemap_changes', ['page' => 'listing', 'model_key' => (string) $model->getKey()]);
    }

    public function test_a_related_dependents_change_leaves_the_owner_urls_alone(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $this->app->instance('test.related-usage-index', new class implements RelatedModelUsageIndex
        {
            public function recordsShowing(string $owner, array $keys): array
            {
                return [SitemapTestModel::class => [7]];
            }
        });
        $this->app->tag(['test.related-usage-index'], RelatedModelUsageIndex::class);

        LaravelSitemap::relatedDependentsChanged(SitemapTestModel::class, [3]);

        $this->assertSame(['7'], DB::table('sitemap_changes')->where('page', 'posts')->pluck('model_key')->all());

        LaravelSitemap::relatedChanged(SitemapTestModel::class, [3]);

        $this->assertDatabaseHas('sitemap_changes', ['page' => 'posts', 'model_key' => '3']);
    }

    public function test_an_untracked_related_change_without_related_model_usage_indexes_runs_no_queries(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        LaravelSitemap::relatedChanged(UntrackedRelatedOwner::class, [3]);

        $this->assertSame(0, $queries);
    }

    public function test_a_deployment_supplies_a_baseline_without_overwriting_recorded_page_changes(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $entry = new class extends SitemapEntry
        {
            public function modificationPage(): string
            {
                return 'landing';
            }

            public function getUrl(): string
            {
                return 'https://example.test/';
            }

            public function changeStrategies(): array
            {
                return [new EloquentModelChanges([SitemapTestModel::class])];
            }
        };
        config(['laravel-sitemap.entries' => [$entry::class], 'laravel-sitemap.deployment_baseline' => true]);
        $this->travelTo(Carbon::parse('2026-01-01 10:00:00 UTC'));
        SitemapTestModel::query()->createQuietly(['published' => true]);

        $this->travelTo(Carbon::parse('2026-01-02 10:00:00 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        $this->assertSame('2026-01-02T10:00:00+00:00', $entry->getLastModificationDate()?->toIso8601String());
        Queue::assertPushed(GenerateSitemap::class);

        $this->travelTo(Carbon::parse('2026-01-03 10:00:00 UTC'));
        SitemapChanges::record(['landing']);

        $this->travelTo(Carbon::parse('2026-01-04 10:00:00 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        $this->assertSame('2026-01-03T10:00:00+00:00', $entry->getLastModificationDate()?->toIso8601String());
    }

    public function test_model_writes_need_no_sitemap_configuration(): void
    {
        config(['laravel-sitemap.entries' => []]);
        Queue::fake([GenerateSitemap::class]);

        $model = SitemapTestModel::query()->create(['published' => true]);

        $this->assertTrue($model->exists);
        Queue::assertNotPushed(GenerateSitemap::class);
        expect(fn () => Bus::dispatchNow(new GenerateSitemap))
            ->toThrow(LogicException::class, 'Configure at least one sitemap entry.');
    }

    public function test_model_counters_only_request_a_rebuild_within_a_transaction(): void
    {
        $model = SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create(['published' => false]));
        Queue::fake([GenerateSitemap::class]);

        $model->increment('views');
        Queue::assertNotPushed(GenerateSitemap::class);

        DB::transaction(function () use ($model): void {
            $model->decrement('views');
            Queue::assertNotPushed(GenerateSitemap::class);
        });

        Queue::assertPushed(GenerateSitemap::class);
    }

    #[DataProvider('priorWrites')]
    public function test_saving_an_unchanged_model_does_not_invalidate_the_sitemap(bool $update): void
    {
        Queue::fake([GenerateSitemap::class]);

        if ($update) {
            $created = SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create(['published' => false]));
            $model = SitemapTestModel::query()->findOrFail($created->getKey());
            $model->update(['published' => true]);
        } else {
            $model = SitemapTestModel::query()->create(['published' => true]);
        }

        Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->sole());

        Queue::fake([GenerateSitemap::class]);
        $model->save();

        $this->assertDatabaseCount('sitemap_changes', 0);
        $this->artisan('sitemap:recover')->assertSuccessful();
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    /** @return array<string, array{bool}> */
    public static function priorWrites(): array
    {
        return ['after creation' => [false], 'after update' => [true]];
    }

    #[DataProvider('modelOperations')]
    public function test_a_later_model_listener_failure_rolls_back_the_change(bool $delete): void
    {
        $model = SitemapTestModel::withoutEvents(fn () => SitemapTestModel::query()->create(['published' => true]));
        Bus::dispatchNow(new GenerateSitemap);
        Queue::fake([GenerateSitemap::class]);

        $fail = static function (): never {
            throw new RuntimeException('Model change failed.');
        };

        if ($delete) {
            SitemapTestModel::deleted($fail);
            $change = fn () => $model->delete();
        } else {
            SitemapTestModel::saved($fail);
            $change = fn () => $model->update(['published' => false]);
        }

        expect($change)->toThrow(RuntimeException::class, 'Model change failed.');

        $this->assertTrue(SitemapTestModel::query()->whereKey($model->getKey())->where('published', true)->exists());
        $this->assertDatabaseCount('sitemap_changes', 0);
        $this->artisan('sitemap:recover')->assertSuccessful();
        Queue::assertNotPushed(GenerateSitemap::class);
    }

    /** @return array<string, array{bool}> */
    public static function modelOperations(): array
    {
        return ['save' => [false], 'delete' => [true]];
    }
}
