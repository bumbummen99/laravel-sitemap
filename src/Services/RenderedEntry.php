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
    private const string RECORD_HEADER = "sitemap-fragments-v1\n";

    private function __construct(
        public ?CarbonImmutable $lastModifiedAt,
        private string $urlData,
    ) {}

    /** @param iterable<string, string> $fragments */
    public static function fromFragments(?CarbonImmutable $lastModifiedAt, iterable $fragments): self
    {
        $stream = new TemporarySitemapStream;
        $stream->append(self::RECORD_HEADER);

        foreach ($fragments as $url => $xml) {
            $stream->append(json_encode([$url, $xml], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        return new self($lastModifiedAt, $stream->contents());
    }

    public static function fromStorage(?string $lastModifiedAt, string $urlData): self
    {
        $date = $lastModifiedAt === null ? null : CarbonImmutable::createFromFormat(DATE_ATOM, $lastModifiedAt);

        if ($lastModifiedAt !== null && ! $date instanceof CarbonImmutable) {
            throw new RuntimeException('A stored sitemap entry is invalid.');
        }

        return new self($date, $urlData);
    }

    /** @return iterable<string, string> */
    public function fragments(): iterable
    {
        if (! str_starts_with($this->urlData, self::RECORD_HEADER)) {
            $storedUrls = json_decode($this->urlData, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($storedUrls) || ! array_is_list($storedUrls)) {
                throw new RuntimeException('A stored sitemap entry is invalid.');
            }

            foreach ($storedUrls as $url) {
                if (! is_array($url) || ! is_string($url['url'] ?? null) || ! is_string($url['xml'] ?? null)) {
                    throw new RuntimeException('A stored sitemap entry has invalid URL data.');
                }

                yield $url['url'] => $url['xml'];
            }

            return;
        }

        $length = strlen($this->urlData);

        for ($offset = strlen(self::RECORD_HEADER); $offset < $length; $offset = $end + 1) {
            $end = strpos($this->urlData, "\n", $offset);

            if ($end === false) {
                throw new RuntimeException('A stored sitemap entry has a truncated URL record.');
            }

            $record = json_decode(substr($this->urlData, $offset, $end - $offset), true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($record) || ! is_string($record[0] ?? null) || ! is_string($record[1] ?? null)) {
                throw new RuntimeException('A stored sitemap entry has invalid URL data.');
            }

            yield $record[0] => $record[1];
        }
    }

    /** @return array{last_modified_at: string|null, url_data: string} */
    public function toStorage(): array
    {
        return [
            'last_modified_at' => $this->lastModifiedAt?->format(DATE_ATOM),
            'url_data' => $this->urlData,
        ];
    }
}
