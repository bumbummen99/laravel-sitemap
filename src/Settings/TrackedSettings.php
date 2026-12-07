<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Settings;

interface TrackedSettings
{
    public function sitemapCacheRevision(): ?string;

    public function setSitemapCacheRevision(?string $revision): void;
}
