<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Orchestra\Testbench\Foundation\Actions\DeleteVendorSymlink;
use Orchestra\Testbench\Foundation\Config;
use function Orchestra\Sidekick\Filesystem\is_symlink;

require __DIR__.'/../../../vendor/autoload.php';

$base = Config::loadFromYaml(getcwd())['laravel'];
$vendor = $base.DIRECTORY_SEPARATOR.'vendor';
if (file_exists($vendor) && ! is_symlink($vendor)) {
    throw new RuntimeException('Refusing to remove a non-symlink Testbench vendor directory.');
}

$app = new Application($base);
(new DeleteVendorSymlink)->handle($app);
if (file_exists($vendor)) {
    throw new RuntimeException('Failed to remove the Testbench vendor link.');
}

foreach ([$app->getCachedServicesPath(), $app->getCachedPackagesPath()] as $path) {
    if (is_file($path) && ! unlink($path)) {
        throw new RuntimeException("Unable to remove the test manifest: {$path}");
    }
}

echo "Removed the Testbench vendor link and manifests for the cold-start experiment.\n";
