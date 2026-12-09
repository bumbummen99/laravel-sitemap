<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal */
final readonly class SitemapPublication
{
    /**
     * @param  string|null  $id  The cached publication, or null when the snapshot was served without caching it.
     * @param  array<string, string>  $files  XML keyed by filename.
     */
    public function __construct(
        public ?string $id,
        public array $files,
    ) {}
}
