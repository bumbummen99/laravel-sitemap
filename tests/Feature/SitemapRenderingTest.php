<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use SkyRaptor\LaravelSitemap\ChangeStrategies\FileModificationTime;
use SkyRaptor\LaravelSitemap\ChangeStrategies\StaticTimestamp;
use SkyRaptor\LaravelSitemap\Contracts\ChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\HasChangeStrategies;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry as SitemapEntryContract;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Http\Controllers\SitemapController;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderOptions;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;
use SkyRaptor\LaravelSitemap\Services\TemporarySitemapStream;
use Spatie\Sitemap\Tags\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(function (): void {
    config(['laravel-sitemap.cache_store' => 'array']);
});

/** @return array<string, string> */
function renderSitemapEntry(SitemapEntryContract $entry): array
{
    if (! Schema::hasTable('sitemap_urls')) {
        foreach (glob(__DIR__.'/../../database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }
    }

    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    app(SitemapGenerator::class)->generate() ?? throw new RuntimeException('The sitemap was not published.');

    return publishedSitemapXml();
}

function streamedSitemapHash(StreamedResponse $response): string
{
    $hash = hash_init('xxh128');
    ob_start(static function (string $data) use ($hash): string {
        hash_update($hash, $data);

        return '';
    }, 8192);

    try {
        $response->sendContent();
    } finally {
        ob_end_flush();
    }

    return hash_final($hash);
}

it('uses the latest static strategy date for a fixed URL', function (): void {
    $entry = new class extends SitemapEntry
    {
        public function getUrl(): string
        {
            return 'https://example.test/static';
        }

        public function changeStrategies(): array
        {
            return [
                new StaticTimestamp(Carbon::parse('2026-01-02 UTC')),
                new StaticTimestamp(Carbon::parse('2026-01-04 UTC')),
            ];
        }
    };

    $files = renderSitemapEntry($entry);
    $document = new SimpleXMLElement($files['sitemap.xml']);

    expect((string) $document->url->lastmod)->toBe('2026-01-04T00:00:00+00:00');
});

it('applies deployment strategy dates to the URLs of custom entries', function (): void {
    $entry = new class implements HasChangeStrategies
    {
        public function modificationPage(): ?string
        {
            return null;
        }

        public function getLastModificationDate(): ?CarbonInterface
        {
            return null;
        }

        public function changeStrategies(): array
        {
            return [new StaticTimestamp(Carbon::parse('2026-01-04 UTC'))];
        }

        public function urls(): iterable
        {
            yield Url::create('https://example.test/undated');
            yield Url::create('https://example.test/older')->setLastModificationDate(Carbon::parse('2026-01-01 UTC'));
            yield Url::create('https://example.test/newer')->setLastModificationDate(Carbon::parse('2026-01-09 UTC'));
        }
    };

    $document = new SimpleXMLElement(renderSitemapEntry($entry)['sitemap.xml']);

    expect(array_map(static fn (SimpleXMLElement $url): string => (string) $url->lastmod, iterator_to_array($document->url, false)))
        ->toBe(['2026-01-04T00:00:00+00:00', '2026-01-04T00:00:00+00:00', '2026-01-09T00:00:00+00:00']);
});

it('uses the latest file modification time as a URL date', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sitemap-mtime-');

    if ($path === false) {
        throw new RuntimeException('Unable to create a file modification test file.');
    }

    try {
        touch($path, strtotime('2026-01-04 UTC'));
        $entry = new class($path) extends SitemapEntry
        {
            public function __construct(private string $path) {}

            public function getUrl(): string
            {
                return 'https://example.test/file';
            }

            /** @return list<ChangeStrategy> */
            public function changeStrategies(): array
            {
                return [new FileModificationTime([$this->path])];
            }
        };

        $files = renderSitemapEntry($entry);
        $document = new SimpleXMLElement($files['sitemap.xml']);

        expect((string) $document->url->lastmod)->toBe('2026-01-04T00:00:00+00:00');
    } finally {
        unlink($path);
    }
});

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

it('captures URL tags before a custom entry mutates them', function (): void {
    Carbon::setTestNow('2026-02-01 UTC');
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
        ->and((string) $index->sitemap[1]->lastmod)->toBe('2026-02-01T00:00:00+00:00');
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

    gc_collect_cycles();
    memory_reset_peak_usage();
    app(SitemapGenerator::class)->generate();
    $files = app(SitemapSnapshotStore::class)->publishedFiles()?->files ?? throw new RuntimeException('The sitemap was not published.');
    $stream = $files->stream('sitemap.xml');
    $hash = $stream->hash();
    $urls = 0;
    $tail = '';
    foreach ($stream->chunks() as $data) {
        $text = $tail.$data;
        $urls += substr_count($text, '<url>');
        $tail = substr($text, -4);
    }
    $generationPeak = memory_get_peak_usage();
    expect($urls)->toBe(50_000);
    unset($files, $stream, $data, $text);
    Cache::store('array')->flush();

    gc_collect_cycles();
    memory_reset_peak_usage();
    $response = app(SitemapController::class)(Request::create('/sitemap.xml'));
    expect($response)->toBeInstanceOf(StreamedResponse::class);
    $restoredHash = streamedSitemapHash($response);
    $restorePeak = memory_get_peak_usage();

    expect($restoredHash)->toBe($hash)
        ->and($generationPeak)->toBeLessThan(128 * 1024 * 1024)
        ->and($restorePeak)->toBeLessThan(128 * 1024 * 1024);
});

it('streams a media-heavy split publication within 128 MiB', function (): void {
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
            for ($index = 0; $index < 50_000; $index++) {
                $tag = Url::create('https://example.test/story/'.$index)
                    ->addAlternate('https://example.test/de/story/'.$index, 'de');
                for ($image = 0; $image < 8; $image++) {
                    $tag->addImage('https://images.example.test/'.$index.'/'.$image.'/'.hash('sha512', "$index:$image").'.jpg');
                }

                if ($index % 100 === 0) {
                    $tag->addVideo('https://example.test/thumb.jpg', 'Clip', 'Description', 'https://example.test/video.mp4')
                        ->addNews('Example', 'en', 'Title', new DateTimeImmutable('2026-01-01'));
                }
                yield $tag;
            }
        }
    };
    app()->instance($entry::class, $entry);
    config([
        'cache.stores.sitemap_disk' => ['driver' => 'file', 'path' => $this->localSitemapPath.'/shared'],
        'laravel-sitemap.cache_store' => 'sitemap_disk',
        'laravel-sitemap.entries' => [$entry::class],
    ]);

    gc_collect_cycles();
    memory_reset_peak_usage();
    app(SitemapGenerator::class)->generate();
    $files = app(SitemapSnapshotStore::class)->publishedFiles()?->files ?? throw new RuntimeException('The sitemap was not published.');
    expect(count($files->names()))->toBeGreaterThan(2);
    $hashes = [];
    $bytes = 0;
    $counts = array_fill_keys(['<url>', '<image:image>', '<video:video>', '<news:news>', '<xhtml:link'], 0);
    foreach ($files->streams() as $name => $stream) {
        expect($stream->size())->toBeLessThanOrEqual(50_000_000);
        $bytes += $stream->size();
        $hashes[$name] = $stream->hash();
        $tails = array_fill_keys(array_keys($counts), '');
        foreach ($stream->chunks() as $data) {
            foreach ($counts as $needle => $count) {
                $text = $tails[$needle].$data;
                $counts[$needle] += substr_count($text, $needle);
                $tails[$needle] = substr($text, -(strlen($needle) - 1));
            }
        }
    }
    expect($bytes)->toBeGreaterThan(98_600_000)
        ->and(array_values($counts))->toBe([50_000, 400_000, 500, 500, 50_000]);
    unset($files);
    Cache::store('sitemap_disk')->flush();

    foreach ($hashes as $name => $expected) {
        $controller = app(SitemapController::class);
        $request = Request::create('/'.$name);
        $response = $name === 'sitemap.xml'
            ? $controller($request)
            : $controller->chunk($request, substr($name, 8, -4));
        expect($response)->toBeInstanceOf(StreamedResponse::class);
        expect(streamedSitemapHash($response))->toBe($expected);
    }
    expect(memory_get_peak_usage())->toBeLessThan(128 * 1024 * 1024);
});

it('renders many small child sitemaps without retaining an open handle per file', function (): void {
    config(['laravel-sitemap.max_tags_per_sitemap' => 1]);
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
            for ($index = 0; $index < 1200; $index++) {
                yield Url::create("https://example.test/$index");
            }
        }
    };
    $files = renderSitemapEntry($entry);

    expect(count($files))->toBe(1201)
        ->and($files['sitemap_1199.xml'])->toContain('https://example.test/1199')
        ->and($files['sitemap_0.xml'])->toContain('https://example.test/0');
});

it('removes temporary sitemap files that killed processes left behind', function (): void {
    $directory = sys_get_temp_dir();
    $abandoned = $directory.DIRECTORY_SEPARATOR.'sitemap-'.bin2hex(random_bytes(16));
    $recent = $directory.DIRECTORY_SEPARATOR.'sitemap-'.bin2hex(random_bytes(16));
    $unrelated = $directory.DIRECTORY_SEPARATOR.'sitemap-'.bin2hex(random_bytes(4));

    foreach ([$abandoned, $recent, $unrelated] as $path) {
        file_put_contents($path, '<urlset/>');
    }
    touch($abandoned, time() - 7200);
    touch($unrelated, time() - 7200);

    try {
        TemporarySitemapStream::pruneAbandoned();

        expect(file_exists($abandoned))->toBeFalse()
            ->and(file_exists($recent))->toBeTrue()
            ->and(file_exists($unrelated))->toBeTrue();
    } finally {
        @unlink($abandoned);
        @unlink($recent);
        @unlink($unrelated);
    }
});
