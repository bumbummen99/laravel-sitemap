<?php

declare(strict_types=1);

$path = __DIR__.'/../../../vendor/larastan/larastan/src/ApplicationResolver.php';
$source = file_get_contents($path);
if ($source === false) {
    throw new RuntimeException('Unable to read the Larastan resolver.');
}

$replacements = [
    "Testbench::create(\$config['laravel'], null, ['extra' => ['dont-discover' => ['*']]])" => "new \\Illuminate\\Foundation\\Application(\$config['laravel'])",
    "Testbench::create(Testbench::applicationBasePath(), null, ['extra' => ['dont-discover' => ['*']]])" => 'new \\Illuminate\\Foundation\\Application(Testbench::applicationBasePath())',
];

foreach ($replacements as $old => $new) {
    if (substr_count($source, $old) !== 1) {
        throw new RuntimeException('Unexpected Larastan resolver; the experiment cannot be applied.');
    }

    $source = str_replace($old, $new, $source);
}

$needle = "    public static function resolve(): Application\n    {\n";
if (substr_count($source, $needle) !== 1) {
    throw new RuntimeException('Unexpected Larastan resolver entry point.');
}

$wrapper = <<<'PHP'
    public static function resolve(): Application
    {
        $basePath = class_exists(Config::class)
            ? Config::loadFromYaml((string) getcwd())['laravel']
            : Testbench::applicationBasePath();
        $basePath = realpath($basePath);
        if ($basePath === false) {
            throw new \RuntimeException('Unable to resolve the Testbench application path.');
        }

        $lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'larastan-experiment-' . hash('sha256', PHP_OS_FAMILY === 'Windows' ? strtolower($basePath) : $basePath) . '.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open the Testbench bootstrap lock.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Unable to acquire the Testbench bootstrap lock.');
            }

            return self::resolveUnlocked();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function resolveUnlocked(): Application
    {
PHP;

$source = str_replace($needle, $wrapper."\n", $source);

if (file_put_contents($path, $source) === false) {
    throw new RuntimeException('Unable to write the experimental resolver.');
}

$path = __DIR__.'/../../../vendor/laravel/framework/src/Illuminate/Foundation/ProviderRepository.php';
$source = file_get_contents($path);
$needle = "    public function shouldRecompile(\$manifest, \$providers)\n    {\n";
if ($source === false || substr_count($source, $needle) !== 1) {
    throw new RuntimeException('Unexpected provider repository; tracing cannot be applied.');
}
if (file_put_contents($path.'.experiment-original', $source) === false) {
    throw new RuntimeException('Unable to back up the provider repository.');
}

$trace = <<<'PHP'
        $classes = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class');
        $path = getenv('LARASTAN_EXPERIMENT_TRACE');
        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('Missing experiment trace path.');
        }
        file_put_contents($path, json_encode([
            'pid' => getmypid(),
            'worker' => in_array('PHPStan\Parallel\WorkerRunner', $classes, true)
                || in_array('PHPStan\Command\WorkerCommand', $classes, true),
            'manifest' => $this->manifestPath,
            'missing' => $manifest === null,
            'recompile' => $manifest === null || $manifest['providers'] != $providers,
        ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
PHP;

if (file_put_contents($path, str_replace($needle, $needle.$trace."\n", $source)) === false) {
    throw new RuntimeException('Unable to write the provider manifest trace.');
}
