<?php

declare(strict_types=1);

namespace LaravelSitemap\LaravelSitemap\Tests;

use LaravelSitemap\LaravelSitemap\LaravelSitemapServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelSitemapServiceProvider::class,
        ];
    }
}
