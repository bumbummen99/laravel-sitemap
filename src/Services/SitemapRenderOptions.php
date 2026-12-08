<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use LogicException;
use RuntimeException;

/** @internal */
final readonly class SitemapRenderOptions
{
    public const int MAX_SITEMAP_ITEMS = 50_000;

    private const string CHUNK_INDEX_PLACEHOLDER = 'SITEMAPINDEXTOKEN';

    private function __construct(
        public int $maxTagsPerSitemap,
        public ?string $stylesheetUrl,
        private string $chunkUrlTemplate,
    ) {}

    public static function fromConfiguration(): self
    {
        $limit = config('laravel-sitemap.max_tags_per_sitemap', self::MAX_SITEMAP_ITEMS);
        $stylesheet = config('laravel-sitemap.stylesheet_url');

        if (! self::validLimit($limit)) {
            throw new LogicException('The maximum number of URLs per sitemap must be between 1 and 50000.');
        }

        if ($stylesheet !== null && ! is_string($stylesheet)) {
            throw new LogicException('The sitemap stylesheet URL must be a string or null.');
        }

        return new self($limit, $stylesheet, route('sitemap.chunk', ['index' => self::CHUNK_INDEX_PLACEHOLDER]));
    }

    public static function fromSnapshot(mixed $options): self
    {
        if (! is_array($options)) {
            throw new RuntimeException('The persisted sitemap snapshot has invalid render options.');
        }

        $limit = $options['max_tags_per_sitemap'] ?? null;
        $stylesheet = $options['stylesheet_url'] ?? null;
        $template = $options['chunk_url_template'] ?? null;

        if (! self::validLimit($limit)
            || ($stylesheet !== null && ! is_string($stylesheet))
            || ! is_string($template)
            || ! str_contains($template, self::CHUNK_INDEX_PLACEHOLDER)) {
            throw new RuntimeException('The persisted sitemap snapshot has invalid render options.');
        }

        return new self($limit, $stylesheet, $template);
    }

    /** @return array{max_tags_per_sitemap: int, stylesheet_url: ?string, chunk_url_template: string} */
    public function toSnapshot(): array
    {
        return [
            'max_tags_per_sitemap' => $this->maxTagsPerSitemap,
            'stylesheet_url' => $this->stylesheetUrl,
            'chunk_url_template' => $this->chunkUrlTemplate,
        ];
    }

    public function chunkUrl(int $index): string
    {
        return str_replace(self::CHUNK_INDEX_PLACEHOLDER, (string) $index, $this->chunkUrlTemplate);
    }

    /** @phpstan-assert-if-true int $limit */
    private static function validLimit(mixed $limit): bool
    {
        return is_int($limit) && $limit >= 1 && $limit <= self::MAX_SITEMAP_ITEMS;
    }
}
