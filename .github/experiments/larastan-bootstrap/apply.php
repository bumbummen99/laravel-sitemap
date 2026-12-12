<?php

declare(strict_types=1);

$path = __DIR__.'/../../../vendor/larastan/larastan/bootstrap.php';
$source = file_get_contents($path);

if ($source === false || substr_count($source, "\ntry {\n") !== 1 || ! str_ends_with($source, "}\n")) {
    throw new RuntimeException('Unexpected Larastan bootstrap; the experiment cannot be applied.');
}

$lock = <<<'PHP'

$lockPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'larastan-experiment-'.hash('sha256', getcwd()).'.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || ! flock($lock, LOCK_EX)) {
    throw new RuntimeException('Unable to lock Larastan bootstrap.');
}
$trace = getenv('LARASTAN_EXPERIMENT_TRACE');
if (! is_string($trace) || $trace === '') {
    throw new RuntimeException('Missing experiment trace path.');
}
$classes = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class');
$event = [
    'pid' => getmypid(),
    'worker' => in_array('PHPStan\Parallel\WorkerRunner', $classes, true)
        || in_array('PHPStan\Command\WorkerCommand', $classes, true),
];
file_put_contents($trace, json_encode(['event' => 'acquired', ...$event], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
PHP;

$finally = <<<'PHP'
 finally {
    file_put_contents($trace, json_encode(['event' => 'released', ...$event], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
    flock($lock, LOCK_UN);
    fclose($lock);
}
PHP;

$source = str_replace("\ntry {\n", $lock."\n\ntry {\n", $source);
$source = substr($source, 0, -2).'}'.$finally."\n";

if (file_put_contents($path, $source) === false) {
    throw new RuntimeException('Unable to write the experimental Larastan bootstrap.');
}
