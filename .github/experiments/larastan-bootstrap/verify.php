<?php

declare(strict_types=1);

$path = getenv('LARASTAN_EXPERIMENT_TRACE');
$lines = is_string($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
if ($lines === false) {
    throw new RuntimeException('Unable to read the bootstrap trace.');
}

$holder = null;
$workers = [];
foreach ($lines as $line) {
    echo $line.PHP_EOL;
    $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($event['event'] === 'acquired') {
        if ($holder !== null) {
            throw new RuntimeException('Bootstraps overlapped despite the lock.');
        }
        $holder = $event['pid'];
        if ($event['worker']) {
            $workers[$holder] = true;
        }
    } elseif ($event['event'] === 'released' && $holder === $event['pid']) {
        $holder = null;
    } else {
        throw new RuntimeException('Invalid bootstrap lock trace.');
    }
}

if ($holder !== null || count($workers) < 2) {
    throw new RuntimeException('The experiment did not complete with at least two PHPStan workers.');
}

echo 'Verified '.count($workers)." distinct PHPStan workers and serialized bootstraps.\n";
