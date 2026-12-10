<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;
use Spatie\Sitemap\Tags\Url;

/** A sitemap entry listing models, so a build re-renders only the models that changed. */
interface KeyedSitemapEntry extends SitemapEntry
{
    /** @return class-string<Model> The model whose recorded changes outdate only its own URLs. */
    public function itemModel(): string;

    /**
     * The URLs of each listed model by its key, or of only the given keys. A key that yields
     * nothing, such as a deleted or hidden model, no longer has URLs.
     *
     * @param  list<string>|null  $keys
     * @return iterable<int|string, iterable<Url>>
     */
    public function urlsByItem(?array $keys = null): iterable;
}
