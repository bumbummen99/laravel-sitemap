<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal One requested file of the published sitemap. */
final readonly class PublishedFile
{
    public ?TemporarySitemapStream $stream;

    /** @param string|TemporarySitemapStream|null $xml The file, or null when the publication has no such file. */
    public function __construct(string|TemporarySitemapStream|null $xml)
    {
        if (is_string($xml)) {
            $stream = new TemporarySitemapStream;
            $stream->append($xml);
            $xml = $stream;
        }

        $this->stream = $xml;
    }

    /** @param SitemapFiles|array<string, string> $files */
    public static function from(SitemapFiles|array $files, string $filename): self
    {
        return new self($files instanceof SitemapFiles ? $files->stream($filename) : ($files[$filename] ?? null));
    }
}
