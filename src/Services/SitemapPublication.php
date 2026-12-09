<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal */
final readonly class SitemapPublication
{
    /**
     * @param  PublicationId|null  $id  The cached publication, or null when the snapshot was served without caching it.
     */
    public function __construct(
        public ?PublicationId $id,
        public SitemapFiles $files,
    ) {}
}
