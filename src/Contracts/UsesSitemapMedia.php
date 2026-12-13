<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * A model whose sitemap URLs show files of configured media owners, such as a post embedding
 * library items. The package indexes these keys when the model is saved, so a media change
 * re-renders only the records using it.
 */
interface UsesSitemapMedia
{
    /** @return array<class-string<Model>, iterable<int|string|null>> Media owner keys per owner class. */
    public function sitemapMediaUsage(): array;
}
