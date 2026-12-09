<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulationEnvironment;
use Symfony\Component\Finder\SplFileInfo;

/*
 * The production topology as real, concurrent operating system processes sharing one MySQL
 * server and one cache server (Redis with SITEMAP_TEST_REDIS=1, otherwise the database cache
 * store): PHP web servers with their own local copies, queue workers, a scheduler running
 * recovery and authors editing posts, while this test crawls every frontend. Mid-run, workers
 * are killed or frozen in the middle of a build, builds crash, the cache server loses its data,
 * a container loses its disk, a frontend joins and a deploy restarts every worker.
 *
 * Killed and frozen workers keep the build lock until its TTL expires; the test releases it
 * right away instead of waiting two minutes. Set SITEMAP_SIMULATION_SECONDS for longer soak
 * runs and SITEMAP_SIMULATION_REPORT=1 to print what happened.
 */

it('serves fresh and consistent sitemaps from a fleet of concurrent processes', function (): void {
    $run = $this->localSitemapPath;
    $busySeconds = max(10, (int) (getenv('SITEMAP_SIMULATION_SECONDS') ?: 30));
    $random = new Randomizer(new Mt19937);
    File::ensureDirectoryExists($run.DIRECTORY_SEPARATOR.SimulationEnvironment::BUILDING_DIRECTORY);
    File::ensureDirectoryExists($run.DIRECTORY_SEPARATOR.SimulationEnvironment::LOG_DIRECTORY);
    SimulationEnvironment::configure($this->app, $run, $run.DIRECTORY_SEPARATOR.'test-process', 'testing');

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Schema::create('failed_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
    Schema::create('cache', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration')->index();
    });
    Schema::create('cache_locks', function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration')->index();
    });
    Cache::store('simulation')->flush();

    $now = now();
    DB::table('sitemap_test_models')->insert(array_map(
        static fn (int $id): array => ['id' => $id, 'published' => true, 'created_at' => $now, 'updated_at' => $now],
        range(1, 400),
    ));

    $stats = [
        'author writes' => 0, 'crawled files' => 0, 'children gone mid-crawl' => 0, 'oldest pending change (s)' => 0,
        'most waiting jobs' => 0, 'recoveries' => 0, 'worker restarts' => 0, 'killed builds' => 0,
        'frozen builds' => 0, 'frozen publications' => 0, 'crashed builds' => 0, 'cache losses' => 0, 'disk losses' => 0, 'deploys' => 0,
        'seconds to converge' => 0.0,
    ];

    $simulation = dirname(__DIR__).DIRECTORY_SEPARATOR.'Simulation'.DIRECTORY_SEPARATOR;
    /** @var list<InvokedProcess> $processes */
    $processes = [];
    $start = function (array $command, array $environment = [], bool $quiet = true) use (&$processes, $run): InvokedProcess {
        $process = Process::forever()->env(['SITEMAP_SIMULATION_RUN' => $run, 'XDEBUG_MODE' => 'off', ...$environment]);

        // Discard chatty output so a full pipe can never block a child process.
        return $processes[] = ($quiet ? $process->quietly() : $process)->start($command);
    };

    /** @var list<array{url: string, copy: string}> $frontends */
    $frontends = [];
    $addFrontend = function () use (&$frontends, $start, $run, $simulation): void {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $copy = $run.DIRECTORY_SEPARATOR.'frontend-'.count($frontends);
        $start(
            [PHP_BINARY, '-S', $address, $simulation.'server.php'],
            ['PHP_CLI_SERVER_WORKERS' => '4', 'SITEMAP_SIMULATION_LOCAL_COPY' => $copy],
        );

        for ($attempt = 0; @fsockopen('127.0.0.1', (int) parse_url('tcp://'.$address, PHP_URL_PORT)) === false; $attempt++) {
            $this->assertLessThan(200, $attempt, 'A frontend server did not start');
            usleep(50_000);
        }

        $frontends[] = ['url' => 'http://'.$address, 'copy' => $copy];
    };

    /** @var array<int, InvokedProcess> $workers */
    $workers = [];
    $expectedExits = [];
    $startWorker = function () use (&$workers, $start, $simulation): void {
        $worker = $start([PHP_BINARY, $simulation.'artisan.php', 'queue:work', 'database', '--sleep=0.2', '--timeout=90']);
        $workers[(int) $worker->id()] = $worker;
    };
    // Like Supervisor: replace workers that exit, and fail on exits nobody caused.
    $superviseWorkers = function () use (&$workers, &$expectedExits, &$stats, $startWorker): void {
        foreach ($workers as $pid => $worker) {
            if ($worker->running()) {
                continue;
            }

            unset($workers[$pid]);
            $result = $worker->wait();
            $this->assertTrue($result->successful() || isset($expectedExits[$pid]), "Worker {$pid} exited with code {$result->exitCode()}");
            $stats['worker restarts']++;
            $startWorker();
        }
    };

    /** @var list<InvokedProcess> $recoveries */
    $recoveries = [];
    $lastRecovery = 0.0;
    // Like the scheduler running sitemap:recover every minute, compressed.
    $schedule = function () use (&$recoveries, &$lastRecovery, &$stats, $start, $simulation): void {
        foreach ($recoveries as $index => $recovery) {
            if (! $recovery->running()) {
                unset($recoveries[$index]);
                $this->assertTrue($recovery->wait()->successful(), 'sitemap:recover failed');
            }
        }

        if (microtime(true) - $lastRecovery >= 3) {
            $lastRecovery = microtime(true);
            $stats['recoveries']++;
            $recoveries[] = $start([PHP_BINARY, $simulation.'artisan.php', 'sitemap:recover']);
        }
    };

    $buildingWorker = function () use (&$workers, $run): InvokedProcess {
        for ($attempt = 0; $attempt < 1500; $attempt++) {
            foreach (File::files($run.DIRECTORY_SEPARATOR.SimulationEnvironment::BUILDING_DIRECTORY) as $marker) {
                $worker = $workers[(int) $marker->getFilename()] ?? null;

                if ($worker?->running()) {
                    return $worker;
                }
            }

            usleep(10_000);
        }

        $this->fail('No worker started a build');
    };
    // The lock TTL would expire on its own two minutes later.
    $expireBuildLock = static fn () => app(SitemapSnapshotCache::class)->generationLock()->forceRelease();
    $publishedRevision = static fn (): ?int => app(SitemapSnapshotStore::class)->publishedRevision();
    // The revision the cache pointer names, or 0 while the cache has none.
    $activeRevision = static fn (): int => app(SitemapSnapshotCache::class)->activePublicationId()->revision ?? 0;

    /** @return array<string, string> Locations with their lastmod, if any. */
    $locations = function (string $xml, string $element, string $what): array {
        $document = new DOMDocument;
        $this->assertTrue(@$document->loadXML($xml), "{$what} is malformed XML");
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $locations = [];

        foreach ($xpath->query($element) ?: [] as $node) {
            $location = trim((string) $xpath->evaluate('string(s:loc)', $node));
            $this->assertArrayNotHasKey($location, $locations, "{$what} lists {$location} twice");
            $locations[$location] = trim((string) $xpath->evaluate('string(s:lastmod)', $node));
        }

        return $locations;
    };

    /** @return list<string> Errors the fleet logged, by message. */
    $loggedErrors = static function () use ($run): array {
        $errors = [];
        foreach (File::files($run.DIRECTORY_SEPARATOR.SimulationEnvironment::LOG_DIRECTORY) as $log) {
            preg_match_all('/^\[[^\]]+\] \w+\.(?:ERROR|CRITICAL|ALERT|EMERGENCY): (.*?)(?: \{"exception".*)?$/m', $log->getContents(), $matches);
            array_push($errors, ...$matches[1]);
        }

        return $errors;
    };

    /** @var array<string, int> $newestLastModified Lastmod per URL, from responses that completed. */
    $newestLastModified = [];
    $published = false;
    /**
     * Crawl every frontend concurrently. Without quiescence, a newer publication may land between
     * an index and its children, so only properties that hold for any interleaving are checked:
     * no request fails once a sitemap was served, and no file shows an older post than a
     * response that completed before it was requested.
     *
     * @return list<list<string>|null> Each frontend's sorted URLs, or null if it was not coherent.
     */
    $crawl = function (bool $quiescent = false) use (&$frontends, &$newestLastModified, &$published, &$stats, $locations, $loggedErrors): array {
        $fetch = static fn (array $urls): array => Http::pool(static fn (Pool $pool): array => array_map(
            static fn (string $key): mixed => $pool->as($key)->timeout(30)->get($urls[$key]),
            array_keys($urls),
        ));
        $publishedBefore = $published;
        $check = function (mixed $response, string $what, bool $child) use (&$published, &$stats, $publishedBefore, $quiescent, $loggedErrors): ?string {
            if (! $response instanceof Response) {
                $this->fail("{$what} failed: ".($response instanceof Throwable ? $response->getMessage() : get_debug_type($response)));
            }

            if (! $quiescent && $child && $response->status() === 404) {
                // The index came from an older publication that had more children.
                $stats['children gone mid-crawl']++;

                return null;
            }

            if (! $publishedBefore && ! $child && $response->status() === 503) {
                return null;
            }

            $this->assertSame(200, $response->status(), "{$what} answered {$response->status()}; logged errors: ".implode(PHP_EOL, array_slice($loggedErrors(), -3)));
            $published = true;
            $stats['crawled files']++;

            return $response->body();
        };

        $indexes = $fetch(array_map(static fn (array $frontend): string => $frontend['url'].'/sitemap.xml', $frontends));
        $children = [];
        $urls = [];

        foreach ($frontends as $server => $frontend) {
            $index = $check($indexes[$server] ?? null, "Frontend {$server}'s index", false);
            $urls[$server] = $index === null ? null : [];

            foreach ($index === null ? [] : array_keys($locations($index, '/s:sitemapindex/s:sitemap', "Frontend {$server}'s index")) as $child) {
                $children["{$server}|{$child}"] = $frontend['url'].parse_url($child, PHP_URL_PATH);
            }
        }

        $before = $newestLastModified;
        foreach ($fetch($children) as $key => $response) {
            $server = (int) explode('|', (string) $key)[0];
            $content = $check($response, "Frontend {$server}'s {$children[$key]}", true);

            if ($content === null) {
                $urls[$server] = null;

                continue;
            }

            foreach ($locations($content, '/s:urlset/s:url', "Frontend {$server}'s {$children[$key]}") as $url => $lastModified) {
                $timestamp = $lastModified === '' ? 0 : Carbon::parse($lastModified)->getTimestamp();
                $this->assertGreaterThanOrEqual($before[$url] ?? 0, $timestamp, "Frontend {$server} served an older version of {$url} than an earlier response");
                $newestLastModified[$url] = max($newestLastModified[$url] ?? 0, $timestamp);

                if ($urls[$server] !== null) {
                    $urls[$server][] = $url;
                }
            }
        }

        return array_map(static function (?array $served): ?array {
            if ($served !== null) {
                sort($served);
            }

            return $served;
        }, $urls);
    };

    $expectedUrls = static function (): array {
        $urls = ['https://example.test/test'];
        foreach (SitemapTestModel::query()->where('published', true)->pluck('id') as $id) {
            $urls[] = 'https://example.test/blog/'.$id;
        }
        sort($urls);

        return $urls;
    };
    $newestPointer = 0;
    $sample = function () use (&$stats, &$newestPointer, $activeRevision): void {
        // A stale build must never switch the fleet back to an older sitemap.
        $pointer = $activeRevision() ?: $newestPointer;
        $this->assertGreaterThanOrEqual($newestPointer, $pointer, 'The published sitemap went back to an older revision');
        $newestPointer = $pointer;

        $oldest = DB::table('sitemap_changes')->min('changed_at');
        $age = $oldest === null ? 0 : (int) Carbon::parse((string) $oldest)->diffInSeconds(now(), true);
        $waiting = DB::table('jobs')->whereNull('reserved_at')->count();
        $stats['oldest pending change (s)'] = max($stats['oldest pending change (s)'], $age);
        $stats['most waiting jobs'] = max($stats['most waiting jobs'], $waiting);

        $this->assertLessThanOrEqual(30, $age, 'A change waited too long for a build');
        // One unique job, plus retries of killed or crashed attempts and duplicates after a cache loss.
        $this->assertLessThanOrEqual(6, $waiting, 'Sitemap jobs piled up');
    };

    try {
        for ($server = 0; $server < 3; $server++) {
            $addFrontend();
        }
        for ($worker = 0; $worker < 4; $worker++) {
            $startWorker();
        }
        $stopFile = $run.DIRECTORY_SEPARATOR.'stop';
        /** @var list<InvokedProcess> $authors */
        $authors = [];
        for ($author = 0; $author < 6; $author++) {
            $authors[] = $start([PHP_BINARY, $simulation.'author.php'], ['SITEMAP_SIMULATION_STOP' => $stopFile], quiet: false);
        }

        $crashTrigger = $run.DIRECTORY_SEPARATOR.SimulationEnvironment::CRASH_TRIGGER;
        $events = [
            [0.15, function () use (&$stats, $crashTrigger): void {
                touch($crashTrigger);
                $stats['crashed builds']++;
            }],
            [0.25, function () use (&$stats, &$expectedExits, $buildingWorker, $expireBuildLock, $run): void {
                $worker = $buildingWorker();
                // The process forgets its id once it has exited.
                $pid = (int) $worker->id();
                $expectedExits[$pid] = true;
                $worker->signal(SIGKILL);
                $worker->wait();
                $expireBuildLock();
                File::delete($run.DIRECTORY_SEPARATOR.SimulationEnvironment::BUILDING_DIRECTORY.DIRECTORY_SEPARATOR.$pid);
                $stats['killed builds']++;
            }],
            [0.4, function () use (&$stats, $buildingWorker, $expireBuildLock, $publishedRevision): void {
                // The frozen build has read its data; a newer build publishes before it resumes.
                $worker = $buildingWorker();
                $worker->signal(SIGSTOP);

                try {
                    $revision = $publishedRevision();
                    $expireBuildLock();

                    for ($attempt = 0; $publishedRevision() === $revision; $attempt++) {
                        $this->assertLessThan(300, $attempt, 'No worker took over from a frozen build');
                        usleep(50_000);
                    }
                } finally {
                    $worker->signal(SIGCONT);
                }
                $stats['frozen builds']++;
            }],
            [0.45, function () use (&$stats, $run, $expireBuildLock, $publishedRevision, $activeRevision): void {
                // A build has committed its revision but not switched over; a newer build publishes first.
                $frozen = $run.DIRECTORY_SEPARATOR.SimulationEnvironment::FROZEN_PUBLICATION;
                touch($run.DIRECTORY_SEPARATOR.SimulationEnvironment::FREEZE_TRIGGER);

                for ($attempt = 0; ! file_exists($frozen); $attempt++) {
                    $this->assertLessThan(300, $attempt, 'No build reached its publication');
                    usleep(50_000);
                }

                try {
                    $revision = $publishedRevision();
                    $expireBuildLock();

                    for ($attempt = 0; $activeRevision() <= $revision; $attempt++) {
                        $this->assertLessThan(300, $attempt, 'No worker published over a frozen publication');
                        usleep(50_000);
                    }
                } finally {
                    File::delete($frozen);
                }

                // Watch while no request could restore the newest sitemap over a stale pointer.
                $newest = $activeRevision();
                for ($check = 0; $check < 20; $check++) {
                    usleep(50_000);
                    $this->assertGreaterThanOrEqual($newest, $activeRevision() ?: $newest, 'A frozen build published over a newer sitemap');
                }
                $stats['frozen publications']++;
            }],
            [0.5, $addFrontend],
            [0.55, function () use (&$stats): void {
                Cache::store('simulation')->flush();
                $stats['cache losses']++;
            }],
            [0.6, function () use (&$stats, $crashTrigger): void {
                touch($crashTrigger);
                $stats['crashed builds']++;
            }],
            [0.65, function () use (&$stats, &$frontends, $random): void {
                File::deleteDirectory($frontends[$random->getInt(0, count($frontends) - 1)]['copy']);
                $stats['disk losses']++;
            }],
            [0.75, function () use (&$stats, $start, $simulation): void {
                $this->assertTrue($start([PHP_BINARY, $simulation.'artisan.php', 'queue:restart'])->wait()->successful());
                $stats['deploys']++;
            }],
        ];

        $startedAt = microtime(true);
        while (($elapsed = (microtime(true) - $startedAt) / $busySeconds) < 1) {
            if ($events !== [] && $elapsed >= $events[0][0]) {
                [, $event] = array_shift($events);
                $event();
            }

            $superviseWorkers();
            $schedule();
            $crawl();
            $sample();
        }

        touch($stopFile);
        foreach ($authors as $author) {
            $result = $author->wait();
            $this->assertTrue($result->successful(), 'An author failed: '.$result->errorOutput());
            $stats['author writes'] += (int) $result->output();
        }
        $this->assertFileDoesNotExist($crashTrigger, 'No build ran after a crash was requested');

        // Quiet down: every frontend must converge on the database within a minute.
        $quietSince = microtime(true);
        $expected = $expectedUrls();
        do {
            if (microtime(true) - $quietSince >= 60) {
                $this->fail(sprintf(
                    'The fleet did not converge on the database: %d changes, %d jobs, builds by [%s], revision %s, served %s of %d; logged errors: %s',
                    DB::table('sitemap_changes')->count(),
                    DB::table('jobs')->count(),
                    implode(',', array_map(static fn (SplFileInfo $marker): string => $marker->getFilename(), File::files($run.DIRECTORY_SEPARATOR.SimulationEnvironment::BUILDING_DIRECTORY))),
                    json_encode($publishedRevision()),
                    json_encode(array_map(static fn (?array $served): ?int => $served === null ? null : count($served), $crawl())),
                    count($expected),
                    implode(PHP_EOL, array_slice($loggedErrors(), -3)),
                ));
            }
            usleep(200_000);
            $superviseWorkers();
            $schedule();
            $idle = DB::table('sitemap_changes')->doesntExist() && DB::table('jobs')->doesntExist()
                && File::files($run.DIRECTORY_SEPARATOR.SimulationEnvironment::BUILDING_DIRECTORY) === [];
        } while (! $idle || $crawl() !== array_fill(0, count($frontends), $expected));
        $stats['seconds to converge'] = round(microtime(true) - $quietSince, 1);

        foreach ($crawl(quiescent: true) as $server => $served) {
            $this->assertSame($expected, $served, "Frontend {$server} did not converge");
        }

        foreach ($recoveries as $recovery) {
            $this->assertTrue($recovery->wait()->successful(), 'sitemap:recover failed');
        }
    } finally {
        foreach ($processes as $process) {
            if ($process->running()) {
                $process->signal(SIGCONT);
                $process->signal(SIGKILL);
                $process->wait();
            }
        }
    }

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('sitemap_entry_result_candidates')->count())->toBe(0);

    $referencedChunks = DB::table('sitemap_entry_results')->where('url_data', 'like', 'chunks:%')->pluck('url_data')
        ->map(static fn (string $data): string => explode(':', $data)[1])->unique()->sort()->values()->all();
    expect(DB::table('sitemap_entry_chunks')->distinct()->orderBy('entry_id')->pluck('entry_id')->all())->toBe($referencedChunks);

    $active = app(SitemapSnapshotCache::class)->activePublicationId();
    expect($active?->revision)->toBe($publishedRevision())
        ->and(array_keys(Cache::store('simulation')->get('sitemap:publications', [])))->toBe([$active?->value]);

    foreach ($frontends as $frontend) {
        $copies = File::directories($frontend['copy']);
        expect(count($copies))->toBeLessThanOrEqual(2)
            ->and(array_filter($copies, static fn (string $copy): bool => str_starts_with(basename($copy), '.staging-')))->toBe([]);
    }

    expect($loggedErrors())->toBe(array_fill(0, $stats['crashed builds'], SimulationEnvironment::CRASH));

    if (getenv('SITEMAP_SIMULATION_REPORT') === '1') {
        fwrite(STDERR, PHP_EOL.json_encode($stats, JSON_PRETTY_PRINT).PHP_EOL);
    }
})->skip(
    getenv('SITEMAP_TEST_MYSQL') !== '1' || ! function_exists('pcntl_signal'),
    'The multi-process simulation needs a shared MySQL server and process signals.',
);
