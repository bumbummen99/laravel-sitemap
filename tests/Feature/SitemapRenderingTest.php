<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry as SitemapEntryContract;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderOptions;
use Spatie\Sitemap\Tags\Url;

/** @return array<string, string> */
function renderSitemapEntry(SitemapEntryContract $entry): array
{
    $renderer = new SitemapRenderer;

    return $renderer->assemble(
        [$renderer->renderEntry($entry)],
        SitemapRenderOptions::fromConfiguration(),
    );
}

it('renders image metadata from a custom URL tag', function (): void {
    $entry = new class extends SitemapEntry
    {
        public function getUrl(): string
        {
            return 'https://example.test/static';
        }

        protected function customizeUrl(Url $url, ?Model $model): Url
        {
            return $url->addImage('https://example.test/images/static.jpg');
        }
    };

    $files = renderSitemapEntry($entry);

    $document = new SimpleXMLElement($files['sitemap.xml']);
    expect((string) $document->url->loc)->toBe('https://example.test/static')
        ->and((string) $document->url->children('http://www.google.com/schemas/sitemap-image/1.1')->image->loc)
        ->toBe('https://example.test/images/static.jpg');
});

it('captures URL tags and the index date before a custom entry mutates them', function (): void {
    $entry = new class(Carbon::parse('2026-01-02 UTC')) implements SitemapEntryContract
    {
        public function __construct(private Carbon $modifiedAt) {}

        public function modificationPage(): ?string
        {
            return null;
        }

        public function getLastModificationDate(): ?CarbonInterface
        {
            return $this->modifiedAt;
        }

        public function urls(): iterable
        {
            $tag = Url::create('https://example.test/first')->setLastModificationDate($this->modifiedAt);
            yield $tag;

            $this->modifiedAt->addDay();
            yield $tag->setUrl('https://example.test/second')->setLastModificationDate($this->modifiedAt);
        }
    };
    config(['laravel-sitemap.max_tags_per_sitemap' => 1]);

    $files = renderSitemapEntry($entry);

    $index = new SimpleXMLElement($files['sitemap.xml']);
    $first = new SimpleXMLElement($files['sitemap_0.xml']);
    $second = new SimpleXMLElement($files['sitemap_1.xml']);

    expect((string) $first->url->loc)->toBe('https://example.test/first')
        ->and((string) $first->url->lastmod)->toBe('2026-01-02T00:00:00+00:00')
        ->and((string) $second->url->loc)->toBe('https://example.test/second')
        ->and((string) $second->url->lastmod)->toBe('2026-01-03T00:00:00+00:00')
        ->and((string) $index->sitemap[1]->lastmod)->toBe('2026-01-02T00:00:00+00:00');
});

it('rejects a sitemap size limit outside the protocol maximum', function (): void {
    config(['laravel-sitemap.max_tags_per_sitemap' => 50001]);

    expect(fn () => SitemapRenderOptions::fromConfiguration())
        ->toThrow(LogicException::class, 'between 1 and 50000');
});

it('splits sitemap files to stay within the protocol byte limit', function (): void {
    config(['laravel-sitemap.max_bytes_per_sitemap' => 1024]);

    $entry = new class implements SitemapEntryContract
    {
        public function modificationPage(): ?string
        {
            return null;
        }

        public function getLastModificationDate(): ?CarbonInterface
        {
            return null;
        }

        public function urls(): iterable
        {
            for ($index = 0; $index < 5; $index++) {
                yield Url::create('https://example.test/'.str_repeat((string) $index, 400));
            }
        }
    };

    $files = renderSitemapEntry($entry);

    expect(count($files))->toBeGreaterThan(2);

    foreach ($files as $xml) {
        expect(strlen($xml))->toBeLessThanOrEqual(1024);
    }
});

it('rejects a single URL fragment that cannot fit in a sitemap file', function (): void {
    config(['laravel-sitemap.max_bytes_per_sitemap' => 1024]);

    $entry = new class implements SitemapEntryContract
    {
        public function modificationPage(): ?string
        {
            return null;
        }

        public function getLastModificationDate(): ?CarbonInterface
        {
            return null;
        }

        public function urls(): iterable
        {
            yield Url::create('https://example.test/'.str_repeat('x', 2000));
        }
    };

    expect(fn () => renderSitemapEntry($entry))
        ->toThrow(LogicException::class, 'A sitemap URL fragment exceeds the configured byte limit.');
});

it('builds and restores a large sitemap within a 128 MiB PHP allocation budget', function (): void {
    $this->loadSitemapMigrations();
    $entry = new class implements SitemapEntryContract
    {
        public function modificationPage(): ?string
        {
            return null;
        }

        public function getLastModificationDate(): ?CarbonInterface
        {
            return null;
        }

        public function urls(): iterable
        {
            $prefix = 'https://example.test/'.str_repeat('a', 380).'/';

            for ($index = 0; $index < 50_000; $index++) {
                yield Url::create($prefix.$index);
            }
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.cache_store' => 'array', 'laravel-sitemap.entries' => [$entry::class]]);

    memory_reset_peak_usage();
    $xml = app(SitemapGenerator::class)->generate()['sitemap.xml'];
    $generationPeak = memory_get_peak_usage();
    $hash = hash('sha256', $xml);
    expect(substr_count($xml, '<url>'))->toBe(50_000);
    unset($xml);
    Cache::store('array')->flush();

    memory_reset_peak_usage();
    $response = $this->get('/sitemap.xml')->assertOk();
    $restorePeak = memory_get_peak_usage();

    expect(hash('sha256', $response->getContent()))->toBe($hash)
        ->and($generationPeak)->toBeLessThan(128 * 1024 * 1024)
        ->and($restorePeak)->toBeLessThan(128 * 1024 * 1024);
});

it('restores snapshots stored in previous URL data formats', function (string $urlData): void {
    $this->loadSitemapMigrations();
    $entry = new class extends SitemapEntry
    {
        public function getUrl(): string
        {
            return 'https://example.test/legacy';
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.cache_store' => 'array', 'laravel-sitemap.entries' => [$entry::class]]);
    app(SitemapGenerator::class)->generate();

    DB::table('sitemap_entry_results')->update(['url_data' => $urlData]);
    Cache::store('array')->flush();

    $this->get('/sitemap.xml')->assertOk()->assertSee('<loc>https://example.test/legacy</loc>', false);
})->with([
    'JSON array' => ['[{"url":"https://example.test/legacy","xml":"<url><loc>https://example.test/legacy</loc></url>"}]'],
    'uncompressed records' => ["sitemap-fragments-v1\n".'["https://example.test/legacy","<url><loc>https://example.test/legacy</loc></url>"]'."\n"],
]);
