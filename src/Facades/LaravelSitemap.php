<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void relatedChanged(class-string<\Illuminate\Database\Eloquent\Model> $owner, list<int|string> $keys)
 * @method static void relatedDependentsChanged(class-string<\Illuminate\Database\Eloquent\Model> $owner, list<int|string> $keys)
 * @method static void modelsChanged(class-string<\Illuminate\Database\Eloquent\Model> $model, iterable<int|string>|null $keys = null, ?string $connection = null)
 * @method static list<class-string<\Illuminate\Database\Eloquent\Model>> trackedModels()
 *
 * @see \SkyRaptor\LaravelSitemap\Services\LaravelSitemap
 */
class LaravelSitemap extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \SkyRaptor\LaravelSitemap\Services\LaravelSitemap::class;
    }
}
