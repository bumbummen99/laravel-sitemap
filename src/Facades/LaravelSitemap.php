<?php

declare(strict_types=1);

namespace LaravelSitemap\LaravelSitemap\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \LaravelSitemap\LaravelSitemap\LaravelSitemap
 */
class LaravelSitemap extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \LaravelSitemap\LaravelSitemap\LaravelSitemap::class;
    }
}
