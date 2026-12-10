<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void mediaChanged(int|string $id)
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
