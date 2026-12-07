<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use SkyRaptor\LaravelSitemap\LaravelSitemapServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelSitemapServiceProvider::class,
        ];
    }
}
