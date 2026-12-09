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
    private const string UNCOMPRESSED_HEADER = "sitemap-fragments-v1\n";

    private const string COMPRESSED_HEADER = "sitemap-fragments-v2\n";

    private const int BLOCK_BYTES = 256 * 1024;

    private function __construct(
        public ?CarbonImmutable $lastModifiedAt,
        private string $urlData,
    ) {}

    /** @param iterable<string, string> $fragments */
    public static function fromFragments(?CarbonImmutable $lastModifiedAt, iterable $fragments): self
    {
        $stream = new TemporarySitemapStream;
        $stream->append(self::COMPRESSED_HEADER);
        $block = '';

        foreach ($fragments as $url => $xml) {
            $record = json_encode([$url, $xml], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

            if ($block !== '' && strlen($block) + strlen($record) > self::BLOCK_BYTES) {
                self::writeBlock($stream, $block);
                $block = '';
            }

            $block .= $record;
        }

        if ($block !== '') {
            self::writeBlock($stream, $block);
        }

        return new self($lastModifiedAt, $stream->contents());
    }

    private static function writeBlock(TemporarySitemapStream $stream, string $block): void
    {
        $compressed = gzencode($block, 1);

        if ($compressed === false) {
            throw new RuntimeException('Unable to compress a sitemap entry block.');
        }

        $stream->append(base64_encode($compressed)."\n");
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
        if (str_starts_with($this->urlData, self::COMPRESSED_HEADER)) {
            foreach (self::lines($this->urlData, strlen(self::COMPRESSED_HEADER)) as $line) {
                $compressed = base64_decode($line, true);
                $block = $compressed === false ? false : @gzdecode($compressed);

                if ($block === false) {
                    throw new RuntimeException('A stored sitemap entry has an invalid compressed block.');
                }

                yield from self::readRecords($block);
            }
        } elseif (str_starts_with($this->urlData, self::UNCOMPRESSED_HEADER)) {
            yield from self::readRecords($this->urlData, strlen(self::UNCOMPRESSED_HEADER));
        } else {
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
        }
    }

    /** @return iterable<string> */
    private static function lines(string $data, int $offset): iterable
    {
        $length = strlen($data);

        for (; $offset < $length; $offset = $end + 1) {
            $end = strpos($data, "\n", $offset);

            if ($end === false) {
                throw new RuntimeException('A stored sitemap entry has a truncated URL record.');
            }

            yield substr($data, $offset, $end - $offset);
        }
    }

    /** @return iterable<string, string> */
    private static function readRecords(string $data, int $offset = 0): iterable
    {
        foreach (self::lines($data, $offset) as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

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
