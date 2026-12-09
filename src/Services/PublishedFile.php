<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal One requested file of the published sitemap. */
final readonly class PublishedFile
{
    /** @param string|null $xml The file contents, or null when the publication has no such file. */
    public function __construct(public ?string $xml) {}

    /** @param array<string, string> $files */
    public static function from(array $files, string $filename): self
    {
        return new self($files[$filename] ?? null);
    }
}
