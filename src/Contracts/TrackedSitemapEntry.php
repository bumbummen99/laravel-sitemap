<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;

interface TrackedSitemapEntry extends SitemapEntry
{
    /** @return list<class-string<Model>> */
    public function trackedModels(): array;

    /** @return list<class-string> */
    public function trackedSettings(): array;

    /** @param 'created'|'updated'|'deleted' $event */
    public function shouldTrackModelChange(Model $model, string $event): bool;

    public function usesMedia(int|string $id): bool;
}
