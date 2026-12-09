<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

// Router for a simulated frontend server: `php -S 127.0.0.1:PORT server.php`, one fresh app per request like PHP-FPM.
// Like PHP-FPM's pool environment: the built-in server leaves process variables out of $_SERVER.
$_SERVER += getenv();
$app = require __DIR__.'/bootstrap.php';
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request = Request::capture());
$response->send();
$kernel->terminate($request, $response);
