<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

interface TrackedSettings
{
    /** The page revision captured before these values were loaded, or null if not cacheable. */
    public function sitemapCacheRevision(): ?string;
}
