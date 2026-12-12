<?php

declare(strict_types=1);

$path = getenv('LARASTAN_EXPERIMENT_TRACE');
$lines = is_string($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
if ($lines === false) {
    throw new RuntimeException('Unable to read the bootstrap trace.');
}

$workers = [];
$recompiles = 0;
foreach ($lines as $line) {
    echo $line.PHP_EOL;
    $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($event['worker']) {
        $workers[$event['pid']] = true;
    }
    $recompiles += (int) $event['recompile'];
}

if (count($workers) < 2) {
    throw new RuntimeException('The experiment did not run at least two PHPStan workers.');
}

if ($recompiles > 1) {
    throw new RuntimeException("The same analysis recompiled the services manifest {$recompiles} times.");
}

echo 'Verified '.count($workers)." distinct PHPStan workers and {$recompiles} manifest recompilations.\n";
