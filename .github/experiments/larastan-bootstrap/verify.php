<?php

declare(strict_types=1);

$path = getenv('LARASTAN_EXPERIMENT_TRACE');
$lines = is_string($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
if ($lines === false) {
    throw new RuntimeException('Unable to read the bootstrap trace.');
}

$workers = [];
foreach ($lines as $line) {
    echo $line.PHP_EOL;
    $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($event['worker']) {
        $workers[$event['pid']] = true;
    }
}

if (count($workers) < 2) {
    throw new RuntimeException('The experiment did not run at least two PHPStan workers.');
}

echo 'Verified '.count($workers)." distinct PHPStan workers.\n";
