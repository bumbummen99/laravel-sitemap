<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal One requested file of the published sitemap. */
final readonly class PublishedFile
{
    /** @param TemporarySitemapStream|null $stream The file, or null when the publication has no such file. */
    public function __construct(public ?TemporarySitemapStream $stream) {}

    public static function from(SitemapFiles $files, string $filename): self
    {
        return new self($files->stream($filename));
    }
}
