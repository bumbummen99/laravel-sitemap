<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Carbon\CarbonInterface;
use Spatie\Sitemap\Tags\Url;

/** A source of sitemap URLs. The deployment timestamp supplied to its methods is immutable. */
interface SitemapEntry
{
    /** Return a stable revision key, or null if changes to a page never invalidate this entry. */
    public function modificationPage(): ?string;

    public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface;

    /** @return iterable<Url> */
    public function urls(CarbonInterface $lastDeployment): iterable;
}
