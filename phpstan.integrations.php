<?php

declare(strict_types=1);

// Optional integrations are analysed only when their package is installed (see the Filament CI job).
$excluded = [];

if (! is_dir(__DIR__.'/vendor/ralphjsmit/laravel-filament-media-library')) {
    $excluded[] = __DIR__.'/src/Integrations/FilamentMediaLibrary';
}

return ['parameters' => ['excludePaths' => ['analyse' => $excluded]]];
