<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Filament\FilamentServiceProvider;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\SupportServiceProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use RalphJSmit\Filament\Explore\Data\FileData;
use RalphJSmit\Filament\MediaLibrary\FilamentMediaLibrary;
use RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryItem;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;
use SkyRaptor\LaravelSitemap\Integrations\FilamentMediaLibrary\RichContentMedia;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use SkyRaptor\LaravelSitemap\Tests\MediaTestCase;
use Spatie\Sitemap\Tags\Url;

/** Requires ralphjsmit/laravel-filament-media-library (see CONTRIBUTING.md); skipped otherwise. */
class FilamentMediaLibraryTest extends MediaTestCase
{
    protected function mediaOwner(): string|array|null
    {
        return MediaLibraryItem::class;
    }

    protected function sitemapEntries(): array
    {
        return [FilamentArticlesEntry::class];
    }

    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            FilamentServiceProvider::class,
            ...parent::getPackageProviders($app),
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        // The MediaLibraryItem model reads its driver from the plugin of the current panel.
        $app->resolving(PanelRegistry::class, function (PanelRegistry $panels): void {
            $panels->register(Panel::make()->id('admin')->default()->plugin(FilamentMediaLibrary::make()));
        });
    }

    protected function setUp(): void
    {
        if (! class_exists(MediaLibraryItem::class)) {
            $this->markTestSkipped('ralphjsmit/laravel-filament-media-library is not installed.');
        }

        parent::setUp();

        FilamentArticlesEntry::$rendered = [];
    }

    protected function seedSitemapRecords(): void
    {
        $migrations = __DIR__.'/../../vendor/ralphjsmit/laravel-filament-media-library/database/migrations';

        foreach (['create_filament_media_library_table', 'create_filament_media_library_folders_table'] as $migration) {
            (require "{$migrations}/{$migration}.php.stub")->up();
        }

        Schema::create('articles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thumbnail_id')->nullable();
            $table->json('content')->nullable();
            $table->boolean('published')->default(true);
            $table->timestamps();
        });

        foreach (range(1, 3) as $item) {
            $this->replaceItemFile(MediaLibraryItem::query()->withoutGlobalScopes()->create(), "item-{$item}.jpg");
        }

        // A thumbnail picked with MediaPicker, a picked image in HTML content and an uploaded image in JSON content.
        FilamentArticle::query()->create(['thumbnail_id' => 1]);
        FilamentArticle::query()->create(['content' => '<p><img src="x" data-id="'.FileData::encryptKeyHash('media-library-item:1').'|thumb"></p>']);
        FilamentArticle::query()->create(['thumbnail_id' => 3, 'content' => ['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['id' => '2']],
        ]]]);
    }

    public function test_rich_content_media_reads_media_library_item_keys(): void
    {
        $picked = FileData::encryptKeyHash('media-library-item:7');
        $folder = FileData::encryptKeyHash('media-library-folder:8');

        $this->assertSame(['7', '9'], RichContentMedia::itemKeys(
            "<img data-id=\"{$picked}\"><img alt='' data-id='9|thumb,webp'><img data-id=\"{$folder}\"><img src=\"7.jpg\"><img data-id=\"{$picked}|thumb\">",
        ));
        $this->assertSame(['7', '9'], RichContentMedia::itemKeys(['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => ['id' => $picked]]]],
            ['type' => 'image', 'attrs' => ['id' => '9']],
            ['type' => 'image', 'attrs' => ['id' => $folder]],
            ['type' => 'text', 'attrs' => ['id' => '10']],
        ]]));
        $this->assertSame([], RichContentMedia::itemKeys(null));
    }

    public function test_media_library_item_changes_re_render_the_articles_showing_them(): void
    {
        $this->replaceItemFile(MediaLibraryItem::query()->findOrFail(1), 'item-1-v2.jpg');

        $this->assertSame(['1', '2'], $this->changedArticles());

        Bus::dispatchNow(new GenerateSitemap);

        $this->assertSame([['1', '2']], FilamentArticlesEntry::$rendered);
        $this->get('/sitemap.xml')->assertOk()->assertSee('https://example.test/media/item-1-v2.jpg', false);

        MediaLibraryItem::query()->findOrFail(2)->update(['alt_text' => 'Renamed']);
        $this->assertSame(['3'], $this->changedArticles());
        Bus::dispatchNow(new GenerateSitemap);

        MediaLibraryItem::query()->findOrFail(3)->delete();
        $this->assertSame(['3'], $this->changedArticles());
    }

    private function replaceItemFile(MediaLibraryItem $item, string $fileName): void
    {
        $item->addMediaFromString('image')->usingFileName($fileName)->toMediaCollection($item->getMediaLibraryCollectionName());
    }

    /** @return list<string> */
    private function changedArticles(): array
    {
        $keys = array_map(fn (array $change): string => (string) $change['model_key'], array_filter(
            $this->pendingChanges(),
            fn (array $change): bool => $change['model'] === FilamentArticle::class,
        ));
        sort($keys);

        return $keys;
    }
}

class FilamentArticle extends SitemapTestModel implements UsesSitemapMedia
{
    protected $table = 'articles';

    protected $casts = ['content' => 'array'];

    public function sitemapMediaUsage(): array
    {
        $content = $this->getAttribute('content');

        return [MediaLibraryItem::class => [
            $this->getAttribute('thumbnail_id'),
            ...RichContentMedia::itemKeys(is_array($content) || is_string($content) ? $content : null),
        ]];
    }

    public function toSitemapTag(): Url|string|array
    {
        $url = Url::create('https://example.test/articles/'.(string) $this->getKey());

        foreach (MediaLibraryItem::query()->whereKey(array_filter($this->sitemapMediaUsage()[MediaLibraryItem::class]))->get() as $item) {
            foreach ($item->getMedia($item->getMediaLibraryCollectionName()) as $media) {
                $url->addImage('https://example.test/media/'.$media->file_name);
            }
        }

        return $url;
    }
}

class FilamentArticlesEntry extends EloquentSitemapEntry
{
    /** @var list<list<string>|null> */
    public static array $rendered = [];

    public function modificationPage(): ?string
    {
        return 'articles';
    }

    public function changeStrategies(): array
    {
        return [new EloquentModelChanges([FilamentArticle::class])];
    }

    public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
    {
        self::$rendered[] = $keys;

        return parent::urlsByItem($keys, $afterKey, $untilKey);
    }

    /** @return Builder<FilamentArticle> */
    protected function query(): Builder
    {
        return FilamentArticle::query();
    }
}
