<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds the records showing media of an owner, such as posts embedding library items, so a media
 * change re-renders only those records. Register implementations with
 * `$app->tag([YourIndex::class], MediaUsageIndex::class)`; without any, no lookup runs.
 */
interface MediaUsageIndex
{
    /**
     * @param  class-string<Model>  $owner
     * @param  non-empty-list<int|string>  $keys
     * @return array<class-string<Model>, list<int|string>> Keys of the records showing the media, per model class.
     */
    public function recordsShowing(string $owner, array $keys): array;
}
