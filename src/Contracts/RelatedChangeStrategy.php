<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;

/** Refreshes a whole entry when related data of the listed owner models changes. */
interface RelatedChangeStrategy extends ChangeStrategy
{
    /** @return class-string<Model> */
    public function owner(): string;

    /** @param non-empty-list<int|string> $keys */
    public function usesAny(array $keys): bool;
}
