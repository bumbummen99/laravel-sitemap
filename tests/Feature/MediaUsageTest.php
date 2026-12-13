<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Facades\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapMediaUsages;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\Article;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\ArticlesEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\LibraryItem;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\MediaPost;
use SkyRaptor\LaravelSitemap\Tests\MediaTestCase;

/** Articles show library items as thumbnail or embedded in content, like Filament Media Library. */
class MediaUsageTest extends MediaTestCase
{
    protected function mediaOwner(): string|array|null
    {
        return LibraryItem::class;
    }

    protected function sitemapEntries(): array
    {
        return [ArticlesEntry::class];
    }

    protected function seedSitemapRecords(): void
    {
        Schema::create('library_items', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });
        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thumbnail_id')->nullable();
            $table->text('content')->nullable();
            $table->boolean('published')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('article_library_item', function (Blueprint $table): void {
            $table->foreignId('article_id');
            $table->foreignId('library_item_id');
            $table->primary(['article_id', 'library_item_id']);
        });

        foreach (range(1, 3) as $item) {
            $this->replaceItemFile($item, "item-{$item}.jpg");
        }

        Article::query()->create(['thumbnail_id' => 1]);
        Article::query()->create(['thumbnail_id' => 2, 'content' => '<p>Intro</p><img data-id="1">']);
        Article::query()->create(['thumbnail_id' => 3]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        ArticlesEntry::$rendered = [];
    }

    public function test_replacing_a_library_item_file_re_renders_only_the_articles_using_it(): void
    {
        $this->replaceItemFile(1, 'item-1-v2.jpg');

        $this->assertSame(['1', '2'], $this->changedArticles());

        Bus::dispatchNow(new GenerateSitemap);

        $this->assertSame([['1', '2']], ArticlesEntry::$rendered);
        $this->get('/sitemap.xml')->assertOk()
            ->assertSee('https://example.test/media/item-1-v2.jpg', false)
            ->assertDontSee('https://example.test/media/item-1.jpg', false);
    }

    public function test_renaming_or_deleting_a_library_item_re_renders_the_articles_using_it(): void
    {
        LibraryItem::query()->findOrFail(3)->update(['name' => 'Renamed']);
        $this->assertSame(['3'], $this->changedArticles());

        Bus::dispatchNow(new GenerateSitemap);
        LibraryItem::query()->findOrFail(1)->delete();

        $this->assertSame(['1', '2'], $this->changedArticles());
    }

    public function test_the_usage_index_follows_article_saves_and_deletes(): void
    {
        Article::query()->findOrFail(1)->update(['thumbnail_id' => 2]);
        Article::query()->findOrFail(3)->delete();

        $this->assertSame(['1 uses 2', '2 uses 1', '2 uses 2'], $this->usages());
    }

    public function test_restoring_a_soft_deleted_article_restores_its_media_usage(): void
    {
        $article = Article::query()->findOrFail(1);
        $article->delete();

        $this->assertSame(['2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());

        $article->restore();

        $this->assertSame(['1 uses 1', '2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());
    }

    public function test_a_rolled_back_soft_delete_restore_keeps_the_usage_index_deleted(): void
    {
        $article = Article::query()->findOrFail(1);
        $article->delete();
        $rolledBack = false;

        try {
            DB::transaction(function () use ($article): void {
                $article->restore();

                throw new RuntimeException('Roll back the restore.');
            });
        } catch (RuntimeException) {
            $rolledBack = true;
        }

        $this->assertTrue($rolledBack);
        $this->assertSame(['2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());
    }

    public function test_changing_an_article_primary_key_moves_its_media_usage(): void
    {
        $article = Article::query()->findOrFail(1);
        $article->setAttribute($article->getKeyName(), 10);
        $article->save();

        $this->assertSame(['10 uses 1', '2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());
    }

    public function test_pivot_media_changes_can_resync_the_usage_index_and_record_the_article_change(): void
    {
        $article = Article::query()->with('libraryItems')->findOrFail(1);

        DB::transaction(function () use ($article): void {
            $article->libraryItems()->attach(3);
            LaravelSitemap::mediaUsageChanged($article);
        });

        $this->assertSame(['1 uses 1', '1 uses 3', '2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());
        $this->assertSame(['1'], $this->changedArticles());

        DB::transaction(function () use ($article): void {
            $article->libraryItems()->detach(3);
            LaravelSitemap::mediaUsageChanged($article);
        });

        $this->assertSame(['1 uses 1', '2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());
    }

    public function test_a_rolled_back_article_save_leaves_the_usage_index_unchanged(): void
    {
        DB::beginTransaction();
        Article::query()->findOrFail(1)->update(['thumbnail_id' => 3]);
        Article::query()->create(['thumbnail_id' => 1]);
        DB::rollBack();

        $this->assertSame(['1 uses 1', '2 uses 1', '2 uses 2', '3 uses 3'], $this->usages());
    }

    public function test_updating_fields_unrelated_to_media_does_not_query_the_usage_index(): void
    {
        $article = Article::query()->findOrFail(1);

        $queries = $this->usageQueries(fn () => $article->update(['published' => false]));

        $this->assertSame([], $queries);
    }

    public function test_sync_skips_empty_index_writes_when_usage_is_unchanged_or_empty(): void
    {
        $article = Article::query()->findOrFail(1);

        $queries = $this->usageQueries(fn () => app(SitemapMediaUsages::class)->sync([$article]));

        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('select', strtolower($queries[0]));

        $queries = $this->usageQueries(fn () => Article::query()->create());

        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('select', strtolower($queries[0]));
    }

    public function test_the_index_command_indexes_existing_records(): void
    {
        DB::table('articles')->insert(['thumbnail_id' => 3, 'content' => '<img data-id="2">']);
        DB::table('sitemap_media_usages')->where('model_key', '1')->delete();

        $this->artisan('sitemap:index-media')->assertSuccessful();

        $this->assertSame(['1 uses 1', '2 uses 1', '2 uses 2', '3 uses 3', '4 uses 2', '4 uses 3'], $this->usages());
    }

    public function test_the_index_command_rejects_models_without_media_usage(): void
    {
        $this->artisan('sitemap:index-media', ['model' => [MediaPost::class]])->assertFailed();
    }

    private function replaceItemFile(int $item, string $fileName): void
    {
        LibraryItem::query()->firstOrCreate(['id' => $item])
            ->addMediaFromString('image')->usingFileName($fileName)->toMediaCollection();
    }

    /** @return list<string> */
    private function changedArticles(): array
    {
        $keys = [];

        foreach ($this->pendingChanges() as $change) {
            $this->assertSame(['page' => 'articles', 'model' => Article::class], ['page' => $change['page'], 'model' => $change['model']]);
            $keys[] = (string) $change['model_key'];
        }

        sort($keys);

        return $keys;
    }

    /** @return list<string> */
    private function usageQueries(Closure $operation): array
    {
        $active = true;
        $queries = [];

        DB::listen(static function (QueryExecuted $query) use (&$active, &$queries): void {
            if ($active && str_contains($query->sql, 'sitemap_media_usages')) {
                $queries[] = $query->sql;
            }
        });

        try {
            $operation();
        } finally {
            $active = false;
        }

        return $queries;
    }

    /** @return list<string> */
    private function usages(): array
    {
        return DB::table('sitemap_media_usages')->orderBy('model_key')->orderBy('media_key')->get()
            ->map(function (object $usage): string {
                $this->assertSame([Article::class, LibraryItem::class], [$usage->model, $usage->media]);

                return $usage->model_key.' uses '.$usage->media_key;
            })->all();
    }
}
