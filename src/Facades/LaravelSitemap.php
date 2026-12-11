<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void mediaChanged(int|string $id)
 * @method static void mediaItemsChanged(list<int|string> $ids)
 * @method static void modelsChanged(class-string<\Illuminate\Database\Eloquent\Model> $model, iterable<int|string>|null $keys = null, ?string $connection = null)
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
