<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal Published files read from the database, with the publication they were committed with. */
final readonly class SitemapPublication
{
    public function __construct(
        public PublicationId $id,
        public SitemapFiles $files,
    ) {}
}
