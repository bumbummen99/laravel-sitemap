<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

/**
 * An entry whose URLs depend on more than its own code, its tracked models' code, the registered
 * routes, the application URL and the installed packages, e.g. on configuration or a helper class.
 */
interface FingerprintedSitemapEntry extends SitemapEntry
{
    /**
     * Values that change whenever the entry's URLs may change apart from its data, so a deployment
     * re-renders the entry. Avoid querying the listed models here.
     *
     * @return array<array-key, mixed>
     */
    public function sitemapFingerprint(): array;
}
