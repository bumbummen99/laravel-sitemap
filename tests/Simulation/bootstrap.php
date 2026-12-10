<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulationEnvironment;
use Spatie\Sitemap\SitemapServiceProvider;

/*
 * Boots the package app for one process of the multi-process simulation (see
 * tests/Feature/MultiProcessSimulationTest.php). The test passes the run directory and,
 * for frontends, the server's own local copy path through the environment.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = Application::create(options: ['extra' => [
    'providers' => [SitemapServiceProvider::class, LaravelSitemapServiceProvider::class],
    'dont-discover' => ['*'],
]]);

$runDirectory = (string) getenv('SITEMAP_SIMULATION_RUN');
SimulationEnvironment::configure(
    $app,
    $runDirectory,
    getenv('SITEMAP_SIMULATION_LOCAL_COPY') ?: $runDirectory.DIRECTORY_SEPARATOR.'local-copy-'.getmypid(),
);

return $app;
