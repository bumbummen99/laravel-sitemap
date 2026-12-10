<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Spatie\Sitemap\Tags\Url;

/**
 * A sitemap entry listing models, so a build re-renders only the models that changed, and renders
 * the whole entry in resumable chunks.
 */
interface KeyedSitemapEntry extends SitemapEntry
{
    /**
     * The keys of listed models whose URLs a change of the given models outdates, or null when
     * only re-rendering the whole entry reflects it.
     *
     * @param  string  $model  The class of the changed models, as recorded.
     * @param  list<string>  $keys
     * @return iterable<int|string>|null
     */
    public function outdatedItemKeys(string $model, array $keys): ?iterable;

    /**
     * The URLs of each listed model by its key: of only the given keys, or else of every model
     * after the given key, in ascending key order. A key that yields nothing, such as a deleted
     * or hidden model, no longer has URLs.
     *
     * @param  list<string>|null  $keys
     * @return iterable<int|string, iterable<Url>>
     */
    public function urlsByItem(?array $keys = null, ?string $afterKey = null): iterable;
}
