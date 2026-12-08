<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

interface TrackedSettings
{
    public function sitemapCacheRevision(): ?string;

    public function setSitemapCacheRevision(?string $revision): void;
}
