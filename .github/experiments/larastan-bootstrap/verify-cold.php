<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Orchestra\Testbench\Foundation\Config;
use function Orchestra\Testbench\laravel_vendor_exists;

require __DIR__.'/../../../vendor/autoload.php';

$app = new Application(Config::loadFromYaml(getcwd())['laravel']);
if (! laravel_vendor_exists($app, getcwd().DIRECTORY_SEPARATOR.'vendor')) {
    throw new RuntimeException('Testbench did not recreate the correct vendor link.');
}
if (! is_file($app->getCachedServicesPath()) || ! is_file($app->getCachedPackagesPath())) {
    throw new RuntimeException('Testbench did not create both manifests.');
}
$packages = require $app->getCachedPackagesPath();
if (! isset($packages['spatie/laravel-sitemap'])) {
    throw new RuntimeException('The sitemap dependency was not discovered.');
}

echo "Verified the vendor link, service manifest and sitemap package discovery.\n";
