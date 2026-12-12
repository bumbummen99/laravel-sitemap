<?php

declare(strict_types=1);

$path = __DIR__.'/../../../vendor/laravel/framework/src/Illuminate/Foundation/ProviderRepository.php';
if (! copy($path.'.experiment-original', $path)) {
    throw new RuntimeException('Unable to restore the provider repository after tracing.');
}
