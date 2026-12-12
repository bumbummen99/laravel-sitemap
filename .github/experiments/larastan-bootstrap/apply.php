<?php

declare(strict_types=1);

$path = __DIR__.'/../../../vendor/larastan/larastan/src/ApplicationResolver.php';
$source = file_get_contents($path);
if ($source === false) {
    throw new RuntimeException('Unable to read the Larastan resolver.');
}

$needle = "        \$resolvingCallback = static function (\$app): void {\n";
if (substr_count($source, $needle) !== 1) {
    throw new RuntimeException('Unexpected Larastan resolver; the experiment cannot be applied.');
}

$isolation = <<<'PHP'
        static $manifestLock = null;
        static $manifestOwner = null;
        static $managedCachePath = null;

        if ($manifestOwner !== null && $manifestOwner !== getmypid()) {
            if (is_resource($manifestLock)) {
                fclose($manifestLock);
            }
            if (($_SERVER['APP_SERVICES_CACHE'] ?? null) === $managedCachePath) {
                unset($_SERVER['APP_SERVICES_CACHE']);
            }
            $manifestLock = $manifestOwner = $managedCachePath = null;
        }

        if (\Illuminate\Support\Env::get('APP_SERVICES_CACHE') === null) {
            $basePath = class_exists(Config::class)
                ? (Config::loadFromYaml($workingPath)['laravel'] ?? Testbench::applicationBasePath())
                : Testbench::applicationBasePath();
            $cacheDirectory = $basePath . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'cache';
            for ($slot = 0; ; $slot++) {
                $lockPath = $cacheDirectory . DIRECTORY_SEPARATOR . 'larastan-services-' . $slot . '.lock';
                $lock = fopen($lockPath, 'c');
                if ($lock === false) {
                    throw new \RuntimeException('Unable to open the service manifest slot lock: ' . $lockPath);
                }
                if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    $manifestLock = $lock;
                    break;
                }
                fclose($lock);
                if (! $wouldBlock) {
                    throw new \RuntimeException('Unable to lock the service manifest slot: ' . $lockPath);
                }
            }

            $manifestOwner = getmypid();
            $managedCachePath = 'bootstrap/cache/larastan-services-' . $slot . '.php';
            $_SERVER['APP_SERVICES_CACHE'] = $managedCachePath;
        }
PHP;

$source = str_replace($needle, $isolation."\n\n".$needle, $source);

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
