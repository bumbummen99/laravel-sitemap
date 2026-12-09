<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

// Artisan for simulated worker and scheduler processes, e.g. `php artisan.php queue:work`.
$app = require __DIR__.'/bootstrap.php';
$kernel = $app->make(Kernel::class);
$status = $kernel->handle($input = new ArgvInput, new ConsoleOutput);
$kernel->terminate($input, $status);

exit($status);
