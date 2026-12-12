<?php

declare(strict_types=1);

$path = getenv('LARASTAN_EXPERIMENT_TRACE');
$lines = is_string($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
if ($lines === false) {
    throw new RuntimeException('Unable to read the bootstrap trace.');
}

$workers = [];
$manifests = [];
$initialEvents = [];
$recompiles = 0;
foreach ($lines as $line) {
    echo $line.PHP_EOL;
    $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($event['worker']) {
        $workers[$event['pid']] = true;
    }
    $initialEvents[$event['pid']] ??= $event;
    if (isset($manifests[$event['pid']]) && $manifests[$event['pid']] !== $event['manifest']) {
        throw new RuntimeException("Process {$event['pid']} used multiple service manifests.");
    }
    $manifests[$event['pid']] = $event['manifest'];
    $recompiles += (int) $event['recompile'];
}

if (count($workers) < 2) {
    throw new RuntimeException('The experiment did not run at least two PHPStan workers.');
}

$workerManifests = array_intersect_key($manifests, $workers);
if (count(array_unique($workerManifests)) !== count($workerManifests)) {
    throw new RuntimeException('PHPStan workers reused a service manifest during the analysis.');
}

foreach ($manifests as $manifest) {
    if (! preg_match('/^larastan-services-\d+\.php$/', basename($manifest)) || ! is_file($manifest)) {
        throw new RuntimeException("The isolated service manifest was not created: {$manifest}");
    }
}

if (in_array('--cold', $argv, true)) {
    foreach (array_keys($workers) as $worker) {
        if (! $initialEvents[$worker]['missing'] || ! $initialEvents[$worker]['recompile']) {
            throw new RuntimeException("Worker {$worker} did not compile a missing service manifest.");
        }
    }
}

echo 'Verified '.count($workers).' PHPStan workers, '.count(array_unique($manifests))." manifest slots and {$recompiles} manifest recompilations.\n";
