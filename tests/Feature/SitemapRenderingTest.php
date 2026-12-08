<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;
use Spatie\Sitemap\Tags\Url;

beforeEach(function (): void {
    config(['laravel-sitemap.cache_store' => 'array']);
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
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $files = app(SitemapRenderer::class)->render();

    $document = new SimpleXMLElement($files['sitemap.xml']);
    expect((string) $document->url->loc)->toBe('https://example.test/static')
        ->and((string) $document->url->children('http://www.google.com/schemas/sitemap-image/1.1')->image->loc)
        ->toBe('https://example.test/images/static.jpg');
});

it('rejects a sitemap size limit outside the protocol maximum', function (): void {
    config(['laravel-sitemap.max_tags_per_sitemap' => 50001]);

    expect(fn () => app(SitemapRenderer::class)->render())
        ->toThrow(LogicException::class, 'between 1 and 50000');
});
