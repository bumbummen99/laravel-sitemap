<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal Names the content-addressed files of a cached publication, so readers can verify every chunk. */
final readonly class PublicationManifest
{
    private const int FORMAT = 4;

    private const string FILENAME_PATTERN = '/\Asitemap(_\d+)?\.xml\z/';

    private const string HASH_PATTERN = '/\A[a-f0-9]{32}\z/';

    /** @param array<string, array{chunks: int, size: int, hash: string}> $files */
    private function __construct(public array $files) {}

    public static function describe(SitemapFiles $sitemaps): self
    {
        $files = [];

        foreach ($sitemaps->described() as $name => $file) {
            $files[$name] = ['chunks' => self::chunksFor($file['size']), 'size' => $file['size'], 'hash' => $file['hash']];
        }

        return new self($files);
    }

    /** The manifest stored in the cache, or null when the value is not a valid manifest. */
    public static function parse(mixed $value): ?self
    {
        if (! is_array($value) || ($value['format'] ?? null) !== self::FORMAT
            || ! is_array($value['files'] ?? null)) {
            return null;
        }

        $files = [];

        foreach ($value['files'] as $name => $metadata) {
            if (! is_string($name) || preg_match(self::FILENAME_PATTERN, $name) !== 1
                || ! is_array($metadata) || ! is_int($metadata['chunks'] ?? null)
                || ! is_int($metadata['size'] ?? null) || $metadata['size'] < 0
                || $metadata['chunks'] !== self::chunksFor($metadata['size'])
                || ! is_string($metadata['hash'] ?? null)
                || preg_match(self::HASH_PATTERN, $metadata['hash']) !== 1) {
                return null;
            }

            $files[$name] = ['chunks' => $metadata['chunks'], 'size' => $metadata['size'], 'hash' => $metadata['hash']];
        }

        return new self($files);
    }

    /** Whether readers can serve it: a build's provisional manifest lists only the child sitemaps assembled so far. */
    public function isServable(): bool
    {
        return isset($this->files['sitemap.xml']);
    }

    /** @return array{format: int, files: array<string, array{chunks: int, size: int, hash: string}>} */
    public function toCache(): array
    {
        return ['format' => self::FORMAT, 'files' => $this->files];
    }

    private static function chunksFor(int $size): int
    {
        return (int) ceil($size / TemporarySitemapStream::CHUNK_BYTES);
    }
}
