<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry as SitemapEntryContract;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderOptions;
use Spatie\Sitemap\Tags\Url;

/** @return array<string, string> */
function renderSitemapEntry(SitemapEntryContract $entry): array
{
    $renderer = new SitemapRenderer;

    return $renderer->assemble(
        [$renderer->renderEntry($entry, CarbonImmutable::parse('2026-01-01 UTC'))],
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

        public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface
        {
            return $this->modifiedAt;
        }

        public function urls(CarbonInterface $lastDeployment): iterable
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

        public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface
        {
            return $lastDeployment;
        }

        public function urls(CarbonInterface $lastDeployment): iterable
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

        public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface
        {
            return $lastDeployment;
        }

        public function urls(CarbonInterface $lastDeployment): iterable
        {
            yield Url::create('https://example.test/'.str_repeat('x', 2000));
        }
    };

    expect(fn () => renderSitemapEntry($entry))
        ->toThrow(LogicException::class, 'A sitemap URL fragment exceeds the configured byte limit.');
});
