<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Spatie\Sitemap\Tags\Url;

/**
 * A sitemap entry that lists its URLs in named groups of child sitemaps, e.g. one group per day of
 * posts, served as /sitemap-{group}.xml. A group exceeding the sitemap limits continues in
 * /sitemap-{group}_1.xml and so on. Ungrouped URLs share the size-based child sitemaps.
 */
interface GroupedSitemapEntry extends SitemapEntry
{
    /**
     * The group listing the URL, as a lowercase slug of up to 64 letters, digits and dashes, or
     * null for none. Derive it from values that rarely change, such as a publication date, since
     * moving a URL re-assembles both groups.
     */
    public function sitemapGroup(Url $url): ?string;
}
