<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Finds the records depending on related data of an owner, so a related-data
 * change re-renders only those records. Register implementations with
 * `$app->tag([YourIndex::class], RelatedModelUsageIndex::class)`; without any, no lookup runs.
 */
interface RelatedModelUsageIndex
{
    /**
     * @param  class-string<Model>  $owner
     * @param  non-empty-list<int|string>  $keys
     * @return array<class-string<Model>, list<int|string>> Keys of the depending records, per model class.
     */
    public function recordsShowing(string $owner, array $keys): array;
}
