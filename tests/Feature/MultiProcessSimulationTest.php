<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Carbon;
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
use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulatedTraffic;
use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulationEnvironment;
use SkyRaptor\LaravelSitemap\Tests\TestCase;
use Symfony\Component\Finder\SplFileInfo;

/*
 * The production topology as real, concurrent operating system processes sharing one MySQL
 * server and one cache server (Redis with SITEMAP_TEST_REDIS=1, otherwise the database cache
 * store): PHP web servers with their own local copies, queue workers, a scheduler running
 * recovery, authors editing posts and crawlers reading sitemaps as often as
 * SITEMAP_SIMULATION_USERS concurrent users (one million by default) do, in real time, while
 * this test crawls every frontend. Workers are killed or frozen in the middle of a build,
 * builds crash, the cache server loses its data, a container loses its disk, a frontend joins
 * and a deploy restarts every worker. Each failure follows as soon as the fleet has published
 * a newer sitemap after the previous one, so nothing waits on a fixed schedule.
 *
 * Killed and frozen workers keep the build lock and chunk lease until their TTLs expire; the test
 * releases them right away instead of waiting two minutes. Set SITEMAP_SIMULATION_SECONDS to keep
 * the traffic going for longer soak runs and SITEMAP_SIMULATION_REPORT=1 to print what happened.
 */

it('serves fresh and consistent sitemaps from a fleet of concurrent processes', function (): void {
    $run = $this->localSitemapPath;
    $soakSeconds = (int) getenv('SITEMAP_SIMULATION_SECONDS');
    $users = SimulatedTraffic::users();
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
    sitemapCacheStore()->flush();

    $now = now();
    DB::table('sitemap_test_models')->insert(array_map(
        static fn (int $id): array => ['id' => $id, 'published' => true, 'created_at' => $now, 'updated_at' => $now],
        range(1, 400),
    ));

    $stats = [
        'users' => $users, 'busy seconds' => 0.0, 'writes' => 0, 'writes per second' => 0.0,
        'target writes per second' => round(SimulatedTraffic::writesPerSecond($users)), 'write spikes' => 0, 'reads' => 0,
        'reads per second' => 0.0, 'target reads per second' => round(SimulatedTraffic::readsPerSecond($users)),
        'read requests' => 0, 'children gone mid-read' => 0, 'crawled files' => 0, 'children gone mid-crawl' => 0,
        'oldest pending change (s)' => 0, 'most waiting jobs' => 0, 'recoveries' => 0, 'worker restarts' => 0,
        'killed builds' => 0, 'frozen builds' => 0, 'frozen publications' => 0, 'crashed builds' => 0, 'cache losses' => 0,
        'disk losses' => 0, 'interrupted local copy installs' => 0, 'deploys' => 0, 'seconds to converge' => 0.0,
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
    // Crawlers find the frontends here.
    $frontendsFile = $run.DIRECTORY_SEPARATOR.'frontends';
    $addFrontend = function () use (&$frontends, $start, $run, $simulation, $frontendsFile): void {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $copy = $run.DIRECTORY_SEPARATOR.'frontend-'.count($frontends);
        $start(
            // Like PHP-FPM, keep compiled scripts in OPcache across requests.
            [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-S', $address, $simulation.'server.php'],
            ['PHP_CLI_SERVER_WORKERS' => '4', 'SITEMAP_SIMULATION_LOCAL_COPY' => $copy],
        );

        for ($attempt = 0; @fsockopen('127.0.0.1', (int) parse_url('tcp://'.$address, PHP_URL_PORT)) === false; $attempt++) {
            $this->assertLessThan(200, $attempt, 'A frontend server did not start');
            usleep(50_000);
        }

        $frontends[] = ['url' => 'http://'.$address, 'copy' => $copy];
        File::put($frontendsFile.'.tmp', implode(PHP_EOL, array_column($frontends, 'url')));
        File::move($frontendsFile.'.tmp', $frontendsFile);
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

    /** @return array{InvokedProcess, string} A worker holding a build that has read its data, and the marker that releases it. */
    $holdBuild = function () use (&$workers, $run): array {
        touch($run.DIRECTORY_SEPARATOR.SimulationEnvironment::HOLD_TRIGGER);

        for ($attempt = 0; $attempt < 1500; $attempt++) {
            foreach (File::files($run.DIRECTORY_SEPARATOR.SimulationEnvironment::BUILDING_DIRECTORY) as $marker) {
                $worker = $workers[(int) $marker->getFilename()] ?? null;

                if ($worker?->running()) {
                    return [$worker, $marker->getPathname()];
                }
            }

            usleep(10_000);
        }

        $this->fail('No worker started a build');
    };
    // The generation lock and chunk leases expire on their own after two minutes.
    $expireBuildLocks = static function (): void {
        app(SitemapSnapshotCache::class)->generationLock()->forceRelease();
        DB::table('sitemap_build_chunks')->update(['leased_until' => 0]);
    };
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
    $lostCopy = null;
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
        $traffic = ['SITEMAP_SIMULATION_STOP' => $stopFile, 'SITEMAP_SIMULATION_USERS' => (string) $users];
        /** @var list<InvokedProcess> $authors */
        $authors = [];
        for ($author = 0; $author < 4; $author++) {
            $authors[] = $start([PHP_BINARY, $simulation.'author.php'], [...$traffic, 'SITEMAP_SIMULATION_AUTHORS' => '4'], quiet: false);
        }
        $reader = $start([PHP_BINARY, $simulation.'reader.php'], [
            ...$traffic,
            'SITEMAP_SIMULATION_FRONTENDS' => $frontendsFile,
            'SITEMAP_SIMULATION_READ_CONCURRENCY' => '32',
        ], quiet: false);

        $crashTrigger = $run.DIRECTORY_SEPARATOR.SimulationEnvironment::CRASH_TRIGGER;
        $crash = function () use (&$stats, $crashTrigger, $superviseWorkers): void {
            touch($crashTrigger);

            for ($attempt = 0; file_exists($crashTrigger); $attempt++) {
                $this->assertLessThan(600, $attempt, 'No build ran after a crash was requested');
                usleep(50_000);
                $superviseWorkers();
            }
            $stats['crashed builds']++;
        };
        $events = [
            'crashed build' => $crash,
            'killed build' => function () use (&$stats, &$expectedExits, $holdBuild, $expireBuildLocks): void {
                [$worker, $marker] = $holdBuild();
                // The process forgets its id once it has exited.
                $expectedExits[(int) $worker->id()] = true;
                $worker->signal(SIGKILL);
                $worker->wait();
                $expireBuildLocks();
                File::delete($marker);
                $stats['killed builds']++;
            },
            'frozen build' => function () use (&$stats, $holdBuild, $expireBuildLocks, $publishedRevision): void {
                // The frozen build has read its data; a newer build publishes before it resumes.
                [$worker, $marker] = $holdBuild();
                $worker->signal(SIGSTOP);

                try {
                    File::delete($marker);
                    $revision = $publishedRevision();
                    $expireBuildLocks();

                    for ($attempt = 0; $publishedRevision() === $revision; $attempt++) {
                        $this->assertLessThan(300, $attempt, 'No worker took over from a frozen build');
                        usleep(50_000);
                    }
                } finally {
                    $worker->signal(SIGCONT);
                }
                $stats['frozen builds']++;
            },
            'frozen publication' => function () use (&$stats, $run, $expireBuildLocks, $publishedRevision, $activeRevision): void {
                // A build has committed its revision but not switched over; a newer build publishes first.
                $frozen = $run.DIRECTORY_SEPARATOR.SimulationEnvironment::FROZEN_PUBLICATION;
                touch($run.DIRECTORY_SEPARATOR.SimulationEnvironment::FREEZE_TRIGGER);

                for ($attempt = 0; ! file_exists($frozen); $attempt++) {
                    $this->assertLessThan(300, $attempt, 'No build reached its publication');
                    usleep(50_000);
                }

                try {
                    $revision = $publishedRevision();
                    $expireBuildLocks();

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
            },
            'added frontend' => $addFrontend,
            'cache loss' => function () use (&$stats): void {
                sitemapCacheStore()->flush();
                $stats['cache losses']++;
            },
            'second crashed build' => $crash,
            'disk loss' => function () use (&$stats, &$frontends, &$lostCopy, $random): void {
                $lostCopy = $frontends[$random->getInt(0, count($frontends) - 1)]['copy'];
                File::deleteDirectory($lostCopy);
                $stats['disk losses']++;
            },
            'deploy' => function () use (&$stats, $start, $simulation): void {
                $this->assertTrue($start([PHP_BINARY, $simulation.'artisan.php', 'queue:restart'])->wait()->successful());
                $stats['deploys']++;
            },
        ];

        // Each failure follows once the fleet has published past the previous one; the first, once it served a sitemap.
        $recovering = 'first publication';
        $recoveredPast = 0;
        $recoveringSince = $startedAt = microtime(true);
        while ($recovering !== null || $events !== [] || microtime(true) - $startedAt < $soakSeconds) {
            $superviseWorkers();
            $schedule();
            $crawl();
            $sample();

            if ($recovering !== null && $activeRevision() > $recoveredPast) {
                $recovering = null;
            }

            if ($recovering !== null) {
                $this->assertLessThan(30, microtime(true) - $recoveringSince, "The fleet did not publish a newer sitemap after the {$recovering}");

                continue;
            }

            if ($events !== []) {
                $recovering = (string) array_key_first($events);
                array_shift($events)();
                $recoveredPast = max($publishedRevision() ?? 0, $activeRevision());
                $recoveringSince = microtime(true);
            }
        }
        $stats['busy seconds'] = round(microtime(true) - $startedAt, 1);

        touch($stopFile);
        foreach ($authors as $author) {
            $result = $author->wait();
            $this->assertTrue($result->successful(), 'An author failed: '.$result->errorOutput());
            ['writes' => $writes, 'spikes' => $spikes] = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
            $stats['writes'] += $writes;
            $stats['write spikes'] += $spikes;
        }

        $result = $reader->wait();
        $this->assertTrue($result->successful(), 'The crawlers failed: '.$result->errorOutput());
        $reads = json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $reads['failures'], 'Crawlers got broken responses: '.implode(PHP_EOL, [...$reads['last failures'], ...array_slice($loggedErrors(), -3)]));
        $this->assertGreaterThan(0, $reads['served'], 'No crawler was served a sitemap');
        $stats['reads'] = $reads['reads'];
        $stats['read requests'] = $reads['requests'];
        $stats['children gone mid-read'] = $reads['gone'];
        $stats['writes per second'] = round($stats['writes'] / $stats['busy seconds']);
        $stats['reads per second'] = round($stats['reads'] / $stats['busy seconds']);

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
        ->and(DB::table('sitemap_builds')->count())->toBe(0)
        ->and(DB::table('sitemap_build_entries')->count())->toBe(0)
        ->and(DB::table('sitemap_staged_urls')->count())->toBe(0)
        ->and(DB::table('sitemap_urls')->where(fn ($query) => $query->whereNull('segment')->orWhere('segment', '<', 0))->count())->toBe(0);

    $active = app(SitemapSnapshotCache::class)->activePublicationId();
    expect($active?->revision)->toBe($publishedRevision())
        ->and($active)->toEqual(app(SitemapSnapshotStore::class)->publishedPublication());

    foreach ($frontends as $frontend) {
        $copies = File::directories($frontend['copy']);
        expect(count($copies))->toBeLessThanOrEqual(2)
            ->and(array_filter($copies, static fn (string $copy): bool => str_starts_with(basename($copy), '.staging-')))->toBe([]);
    }

    // Installing a local copy is best effort: a server reports it when its disk vanishes mid-install, and serves on.
    $interruptedInstalls = array_filter($loggedErrors(), static fn (string $error): bool => str_contains($error, "[{$lostCopy}]")
        || str_contains($error, '['.$lostCopy.DIRECTORY_SEPARATOR));
    $stats['interrupted local copy installs'] = count($interruptedInstalls);
    expect(array_values(array_diff_key($loggedErrors(), $interruptedInstalls)))->toBe(array_fill(0, $stats['crashed builds'], SimulationEnvironment::CRASH));

    if (getenv('SITEMAP_SIMULATION_REPORT') === '1') {
        fwrite(STDERR, PHP_EOL.json_encode($stats, JSON_PRETTY_PRINT).PHP_EOL);
    }
})->skip(
    TestCase::serverDatabase() !== 'mysql' || ! function_exists('pcntl_signal'),
    'The multi-process simulation needs a shared MySQL server and process signals.',
);
