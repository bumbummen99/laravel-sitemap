<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * The rendered XML of one sitemap entry. It is stored so later builds and cold reads
 * can assemble the sitemap without loading the entry's source again.
 *
 * @internal
 */
final readonly class RenderedEntry
{
    /** @param list<array{url: string, xml: string}> $urls Unique URL fragments in render order. */
    public function __construct(
        public ?CarbonImmutable $lastModifiedAt,
        public array $urls,
    ) {}

    public static function fromStorage(?string $lastModifiedAt, string $urlData): self
    {
        $date = $lastModifiedAt === null ? null : CarbonImmutable::createFromFormat(DATE_ATOM, $lastModifiedAt);
        $storedUrls = json_decode($urlData, true, flags: JSON_THROW_ON_ERROR);

        if (($lastModifiedAt !== null && ! $date instanceof CarbonImmutable) || ! is_array($storedUrls) || ! array_is_list($storedUrls)) {
            throw new RuntimeException('A stored sitemap entry is invalid.');
        }

        $urls = [];

        foreach ($storedUrls as $url) {
            if (! is_array($url) || ! is_string($url['url'] ?? null) || ! is_string($url['xml'] ?? null)) {
                throw new RuntimeException('A stored sitemap entry has invalid URL data.');
            }

            $urls[] = ['url' => $url['url'], 'xml' => $url['xml']];
        }

        return new self($date, $urls);
    }

    /** @return array{last_modified_at: string|null, url_data: string} */
    public function toStorage(): array
    {
        return [
            'last_modified_at' => $this->lastModifiedAt?->format(DATE_ATOM),
            'url_data' => json_encode($this->urls, JSON_THROW_ON_ERROR),
        ];
    }
}
