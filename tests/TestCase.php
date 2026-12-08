<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use Spatie\Sitemap\SitemapServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            SitemapServiceProvider::class,
            LaravelSitemapServiceProvider::class,
        ];
    }
}
