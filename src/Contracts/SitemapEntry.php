<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Carbon\CarbonInterface;
use Spatie\Sitemap\Tags\Url;

/** A source of sitemap URLs. */
interface SitemapEntry
{
    /** Return a stable revision key, or null if changes to a page never invalidate this entry. */
    public function modificationPage(): ?string;

    /** The entry's last modification, or null when it is unknown; the sitemap index omits unknown dates. */
    public function getLastModificationDate(): ?CarbonInterface;

    /** @return iterable<Url> */
    public function urls(): iterable;
}
