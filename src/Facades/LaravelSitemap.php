<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void mediaChanged(int|string $key)
 * @method static void mediaUsageChanged(\Illuminate\Database\Eloquent\Model&\SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia $model)
 * @method static void ownerMediaChanged(class-string<\Illuminate\Database\Eloquent\Model> $owner, list<int|string> $keys)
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
