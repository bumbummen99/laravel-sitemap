<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SkyRaptor\LaravelSitemap\Enums\GenerationAttempt;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Jobs\RenderSitemapEntry;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapDependencies;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SimulatedPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulatedTraffic;

/*
 * A busy afternoon on a large publishing platform, replayed deterministically in one process.
 * SITEMAP_SIMULATION_USERS concurrent users (one million by default) drive traffic that ramps
 * up to a peak and back, with viral spikes. Their writes are real database rows plus one
 * recorded change each, as every web request records its own; a few per tick go through
 * Eloquent change tracking. Reads within one tick on one frontend see the same local copy, so
 * each frontend that receives traffic is crawled and verified once per tick, and a repeated
 * read checks that assumption.
 *
 * Frontend servers keep their own local copies, worker servers consume a real database queue
 * and a scheduler runs recovery. Other processes run after a build has read its data and
 * before it publishes, where production races happen: authors publish and crawlers read, a
 * second worker picks up a follow-up job, a stalled worker loses its lock and workers crash.
 * The cache fails over while a worker publishes during a frontend's restore, and containers
 * are replaced. Time is simulated, so nothing waits. Raise SITEMAP_SIMULATION_SCALE or vary
 * SITEMAP_SIMULATION_SEED for longer soak runs; a failure message names the seed and tick
 * that reproduce it.
 */

const SIMULATED_CRASH = 'Simulated worker crash.';

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
        'laravel-sitemap.debounce' => 10,
        'laravel-sitemap.max_tags_per_sitemap' => 200,
        'queue.default' => 'database',
        'queue.connections.database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 120,
        ],
        'queue.failed' => ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs'],
    ]);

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
});

it('stays consistent, fresh and free of leftovers through a busy afternoon on a large site', function (): void {
    $scale = max(1, (int) getenv('SITEMAP_SIMULATION_SCALE'));
    $seed = (int) (getenv('SITEMAP_SIMULATION_SEED') ?: 20261209);
    $random = new Randomizer(new Mt19937($seed));
    // Its own stream, so the traffic schedule does not shift with how much else is randomized.
    $traffic = new Randomizer(new Mt19937($seed + 1));
    $users = SimulatedTraffic::users();
    $ticks = 80 * $scale;
    $tick = 0;
    $where = static function () use ($seed, &$tick): string {
        return " (seed {$seed}, tick {$tick})";
    };

    $reported = [];
    $handler = app(ExceptionHandler::class);
    assert($handler instanceof Handler);
    $handler->reportable(function (Throwable $exception) use (&$reported): bool {
        $reported[] = $exception->getMessage();

        return false;
    });
    $this->travelTo(Carbon::parse('2026-03-10 13:00:00 UTC'));

    $now = now();
    // Auto-incremented, so the fresh table numbers the posts 1 to N on every database.
    foreach (array_chunk(range(1, 250 * $scale), 500) as $ids) {
        DB::table('sitemap_test_models')->insert(array_fill(0, count($ids), ['published' => true, 'created_at' => $now, 'updated_at' => $now]));
    }

    $servers = [];
    $addServer = function () use (&$servers): void {
        $servers[] = $this->localSitemapPath.DIRECTORY_SEPARATOR.'frontend-'.count($servers);
    };
    for ($server = 0; $server < 6; $server++) {
        $addServer();
    }

    $expectedUrls = static function (): array {
        $urls = ['https://example.test/test'];
        foreach (SitemapTestModel::query()->where('published', true)->pluck('id') as $id) {
            $urls[] = 'https://example.test/blog/'.$id;
        }
        sort($urls);

        return $urls;
    };

    /** @return array<string, string> Locations with their lastmod, if any. */
    $parse = function (string $xml, string $element) use ($where): array {
        $document = new DOMDocument;
        $this->assertTrue(@$document->loadXML($xml), 'A server returned malformed XML'.$where());
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $nodes = $xpath->query($element) ?: [];
        $locations = [];
        foreach ($nodes as $node) {
            $location = trim($xpath->evaluate('string(s:loc)', $node));
            $locations[$location] = trim($xpath->evaluate('string(s:lastmod)', $node));
        }
        $this->assertCount(count($nodes), $locations, 'A sitemap listed a URL twice'.$where());

        return $locations;
    };
    // Servers serve the same documents many times; each distinct one is parsed once.
    $parsed = [];
    $locations = static function (string $xml, string $element) use (&$parsed, $parse): array {
        return $parsed[hash('xxh128', $element."\n".$xml)] ??= $parse($xml, $element);
    };

    $highestRevision = null;
    $contentByRevision = [];
    $newestLastModified = [];
    $timestamps = ['' => 0];
    $crawl = function (int $server) use (&$servers, &$highestRevision, &$contentByRevision, &$newestLastModified, &$timestamps, $locations, $where): ?array {
        config(['laravel-sitemap.local_copy_path' => $servers[$server]]);
        $revisionBefore = app(SitemapSnapshotCache::class)->activePublicationId()?->revision;
        $response = $this->get('/sitemap.xml');

        if ($response->getStatusCode() === 503) {
            $this->assertNull($highestRevision, 'A published sitemap became unavailable'.$where());

            return null;
        }

        $response->assertOk();
        $root = (string) $response->getContent();
        $children = $locations($root, '/s:sitemapindex/s:sitemap');
        $entries = $children === [] ? $locations($root, '/s:urlset/s:url') : [];

        foreach (array_keys($children) as $child) {
            $content = (string) $this->get((string) parse_url($child, PHP_URL_PATH))->assertOk()->getContent();
            $childEntries = $locations($content, '/s:urlset/s:url');
            $this->assertSame([], array_intersect_key($entries, $childEntries), 'Two child sitemaps listed the same URL'.$where());
            $entries += $childEntries;
        }

        $regressions = [];
        foreach ($entries as $url => $lastModified) {
            // Posts are only ever touched forward, so an older lastmod means older content was published.
            $timestamp = $timestamps[$lastModified] ??= Carbon::parse($lastModified)->getTimestamp();
            $previous = $newestLastModified[$url] ?? 0;

            if ($timestamp < $previous) {
                $regressions[$url] = ['previous' => $previous, 'served' => $timestamp];
            }
            $newestLastModified[$url] = $timestamp;
        }
        $this->assertSame([], $regressions, 'A server published older URL versions'.$where());

        $urls = array_keys($entries);
        sort($urls);

        $revision = app(SitemapSnapshotCache::class)->activePublicationId()?->revision;
        $this->assertNotNull($revision, 'A served sitemap has no active publication'.$where());
        // Builds publish right after committing, so between requests the cache must point at the latest commit.
        $this->assertSame(app(SitemapSnapshotStore::class)->publishedRevision(), $revision, 'The cache points at an older sitemap than the database'.$where());
        $this->assertGreaterThanOrEqual($highestRevision ?? 0, $revision, 'A server served an older sitemap'.$where());
        $highestRevision = $revision;

        // A build that publishes mid-request leaves the served (older) content unattributable to one revision.
        if ($revisionBefore === $revision) {
            $digest = hash('xxh128', implode("\n", $urls));
            $this->assertSame($contentByRevision[$revision] ??= $digest, $digest, 'Servers disagree about a revision'.$where());
        }

        return $urls;
    };

    $waitingJobs = static fn (string $job): int => DB::table('jobs')->whereNull('reserved_at')
        ->where('payload', 'like', '%'.class_basename($job).'%')->count();
    // Before Laravel 13, a retried attempt force-releases the unique lock of the follow-up queued after it.
    $forceReleasedLocks = 0;
    $assertNoPileUp = function () use ($waitingJobs, $where, &$forceReleasedLocks): void {
        $waiting = $waitingJobs(GenerateSitemap::class);
        $forceReleasedLocks = $waiting === 0 ? 0 : $forceReleasedLocks;
        // One unique follow-up plus, at most, a crashed attempt waiting for its retry.
        $this->assertLessThanOrEqual(2 + $forceReleasedLocks, $waiting, 'Sitemap jobs piled up'.$where());
        // At most one render per entry for the current build, plus stale ones from before a publication.
        $this->assertLessThanOrEqual(2 * count(config('laravel-sitemap.entries')), $waitingJobs(RenderSitemapEntry::class), 'Render jobs piled up'.$where());
    };

    // Popular posts are written repeatedly; each write still records its own change.
    $randomIds = static function (int $count) use ($random): array {
        $maxId = (int) SitemapTestModel::query()->max('id');
        $ids = [];
        for ($id = 0; $id < $count; $id++) {
            $ids[] = $random->getInt(1, $maxId);
        }

        return $ids;
    };

    // Writes from other web servers, applied set-based: each still records its own change.
    $bulkWrite = static function (int $writes) use ($randomIds): void {
        if ($writes === 0) {
            return;
        }

        $now = now();
        $pages = array_values(array_unique(array_column(app(SitemapDependencies::class)->changesForModel(new SitemapTestModel, 'updated'), 'page')));
        $creates = intdiv($writes, 400);
        $toggles = intdiv($writes, 50);
        $deletes = intdiv($writes, 1000);
        $posts = DB::table('sitemap_test_models');

        DB::transaction(static function () use ($writes, $now, $pages, $creates, $toggles, $deletes, $posts, $randomIds): void {
            $written = [];

            if ($creates > 0) {
                $firstId = (int) $posts->clone()->max('id') + 1;
                $posts->clone()->insert(array_fill(0, $creates, ['published' => true, 'created_at' => $now, 'updated_at' => $now]));
                array_push($written, ...range($firstId, $firstId + $creates - 1));
            }

            foreach (array_chunk($randomIds($writes - $creates - $toggles - $deletes), 500) as $ids) {
                $posts->clone()->whereIn('id', $ids)->update(['updated_at' => $now]);
                array_push($written, ...$ids);
            }

            foreach (array_chunk($randomIds($toggles), 500) as $ids) {
                $posts->clone()->whereIn('id', $ids)->update(['published' => DB::raw('NOT published'), 'updated_at' => $now]);
                array_push($written, ...$ids);
            }

            $deleted = $randomIds($deletes);
            $posts->clone()->whereIn('id', $deleted)->delete();
            array_push($written, ...$deleted);

            // Each write records its post's change, as TracksSitemapChanges would; their dispatches
            // collapse into the one unique build job.
            SitemapChanges::record($pages);
            $change = static fn (int $id): array => array_map(static fn (string $page): array => [
                'page' => $page, 'model' => SitemapTestModel::class, 'model_key' => (string) $id, 'full' => false, 'changed_at' => $now->toDateTimeString(),
            ], $pages);
            foreach (array_chunk(array_merge(...array_map($change, $written)), 500) as $rows) {
                DB::table('sitemap_changes')->insert($rows);
            }
        });
    };

    $publish = function (int $writes) use ($random, $assertNoPileUp, $bulkWrite): void {
        // A few writes per batch go through Eloquent change tracking; the rest land in bulk.
        $tracked = min($writes, 3);
        $bulkWrite($writes - $tracked);

        for ($write = 0; $write < $tracked; $write++) {
            $roll = $random->getInt(1, 100);

            if ($roll <= 45) {
                SitemapTestModel::query()->create(['published' => true]);
            } elseif (($post = SitemapTestModel::query()->find($random->getInt(1, (int) SitemapTestModel::query()->max('id')))) !== null) {
                match (true) {
                    $roll <= 80 => $post->touch(),
                    $roll <= 92 => $post->update(['published' => ! $post->published]),
                    default => $post->delete(),
                };
            }

            $assertNoPileUp();
        }
    };

    $worker = app('queue.worker');
    $options = new WorkerOptions(timeout: 0, sleep: 0, maxTries: 0);
    $dueJobs = static fn (): bool => DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->exists();

    $exercised = [
        'mid-build writes' => 0,
        'mid-build reads' => 0,
        'contended workers' => 0,
        'stalled workers' => 0,
        'crashes' => 0,
        'racing restores' => 0,
        'fresh checks' => 0,
        'traffic spikes' => 0,
        'large backlogs' => 0,
    ];
    $served = ['reads' => 0, 'writes' => 0];
    $tickWrites = 0;
    $inBuild = false;
    // Only the coordinator builds under the generation lock; parallel render jobs do not.
    $runningJobs = [];
    // A stalled worker loses its lock to another, so its build no longer holds off contenders.
    $lockLost = false;
    $releasesByOwner = property_exists(GenerateSitemap::class, 'uniqueLockOwner');
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$runningJobs, &$lockLost, &$forceReleasedLocks, $releasesByOwner): void {
        $lockLost = $runningJobs === [] ? false : $lockLost;
        $runningJobs[] = $event->job->resolveName();

        if (! $releasesByOwner && $event->job->resolveName() === GenerateSitemap::class && $event->job->attempts() > 1) {
            $forceReleasedLocks++;
        }
    });
    Event::listen([JobProcessed::class, JobExceptionOccurred::class], function () use (&$runningJobs): void {
        array_pop($runningJobs);
    });
    app()->instance(SimulatedPostsEntry::class, new SimulatedPostsEntry(function () use (
        &$inBuild,
        &$lockLost,
        &$exercised,
        &$servers,
        &$tickWrites,
        $random,
        $publish,
        $crawl,
        $where,
    ): void {
        if ($inBuild) {
            return;
        }

        $inBuild = true;

        try {
            if ($random->getInt(1, 100) <= 4) {
                $exercised['crashes']++;

                throw new RuntimeException(SIMULATED_CRASH);
            }

            if ($random->getInt(1, 100) <= 50) {
                $exercised['mid-build writes']++;
                // Users keep writing while the build runs.
                $publish($random->getInt(1, max(1, intdiv($tickWrites, 4))));
            }

            if ($random->getInt(1, 100) <= 50) {
                $exercised['mid-build reads']++;
                $crawl($random->getInt(0, count($servers) - 1));
            }

            if ($random->getInt(1, 100) <= 5) {
                // The worker stalls past its lock TTL; another one builds and publishes meanwhile.
                $exercised['stalled workers']++;
                sitemapCacheStore()->lock(SitemapSnapshotCache::LOCK_KEY)->forceRelease();
                $lockLost = true;
                SitemapTestModel::query()->create(['published' => true]);
                $this->assertNotSame(GenerationAttempt::LockHeld, app(SitemapGenerator::class)->tryGeneratePending(), 'A worker could not take over an expired lock'.$where());
            }
        } finally {
            $inBuild = false;
        }
    }));
    config(['laravel-sitemap.entries' => [SitemapTestEntry::class, SimulatedPostsEntry::class]]);

    $raceNextRestore = false;
    $filesStored = false;
    $contend = function () use (&$inBuild, &$exercised, $where, $worker, $options, $dueJobs): void {
        // Another worker server takes the job queued by a new change and finds this build publishing.
        $exercised['contended workers']++;
        $inBuild = true;

        try {
            SitemapTestModel::query()->create(['published' => true]);
            $this->travel(GenerateSitemap::debounceSeconds() + 1)->seconds();
            $this->assertTrue($dueJobs(), 'A change queued no build'.$where());
            $worker->runNextJob('database', 'default', $options);
            $this->assertSame(GenerationAttempt::LockHeld, app(SitemapGenerator::class)->tryGeneratePending(), 'Two workers built at once'.$where());
        } finally {
            $inBuild = false;
        }
    };
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$filesStored, &$raceNextRestore, &$inBuild, &$exercised, &$runningJobs, $where): void {
        $sql = strtolower(ltrim($query->sql));

        if (str_starts_with($sql, 'insert') && str_contains($sql, 'sitemap_snapshots')) {
            $filesStored = true;

            return;
        }

        if (! $raceNextRestore || $inBuild || $runningJobs !== [] || ! str_starts_with($sql, 'select') || ! str_contains($sql, 'sitemap_published_files')) {
            return;
        }

        // A frontend is reading the stored files after a lost cache; a worker publishes newer ones first.
        $raceNextRestore = false;
        $exercised['racing restores']++;
        $inBuild = true;

        try {
            SitemapTestModel::query()->create(['published' => true]);
            $this->assertNotSame(GenerationAttempt::LockHeld, app(SitemapGenerator::class)->tryGeneratePending(), 'A worker could not build during a restore'.$where());
        } finally {
            $inBuild = false;
        }
    });
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$filesStored, &$inBuild, &$lockLost, &$runningJobs, $random, $contend): void {
        if (! $filesStored || $event->connection->transactionLevel() !== 0) {
            return;
        }

        $filesStored = false;

        if (! $inBuild && ! $lockLost && end($runningJobs) === GenerateSitemap::class && $random->getInt(1, 100) <= 30) {
            $contend();
        }
    });

    // Each build cycle may fan out one render job per entry besides its coordinator and follow-up.
    $jobsPerCycle = count(config('laravel-sitemap.entries')) + 2;
    $runWorkers = function () use ($worker, $options, $dueJobs, $where, $jobsPerCycle): void {
        for ($job = 0; $job < 20 * $jobsPerCycle; $job++) {
            if (! $dueJobs()) {
                return;
            }

            $worker->runNextJob('database', 'default', $options);
        }

        $this->fail('The worker servers could not drain the queue'.$where());
    };

    // The first crawler arrives before any sitemap exists and triggers the first build.
    expect($crawl(0))->toBeNull();

    for ($tick = 1; $tick <= $ticks; $tick++) {
        // Traffic ramps up to a mid-afternoon peak and back down, with an occasional viral spike.
        $load = 0.4 + 0.6 * sin(M_PI * $tick / $ticks);

        if ($traffic->nextFloat() < SimulatedTraffic::SPIKE_CHANCE) {
            $exercised['traffic spikes']++;
            $load *= SimulatedTraffic::SPIKE_FACTOR;
        }

        $tickWrites = (int) round($users * SimulatedTraffic::WRITES_PER_USER * $load);
        $reads = (int) round($users * SimulatedTraffic::READS_PER_USER * $load);
        $publish($tickWrites);
        $served['writes'] += $tickWrites;
        $this->travel(SimulatedTraffic::TICK_SECONDS)->seconds();

        if ($tick % 2 === 0) {
            if (DB::table('sitemap_changes')->count() > 10_000) {
                $exercised['large backlogs']++;
            }

            $this->artisan('sitemap:recover')->assertSuccessful();
        }

        if ($tick % 40 === 20) {
            File::deleteDirectory($servers[$random->getInt(0, count($servers) - 1)]);
        }

        if ($tick === intdiv($ticks, 2)) {
            $addServer();
        }

        $runWorkers();

        if (SitemapChange::hasPending()) {
            $this->assertGreaterThan(0, DB::table('jobs')->count(), 'Pending changes have no queued build'.$where());
            $oldest = Carbon::parse(SitemapChange::query()->min('changed_at'));
            $this->assertLessThanOrEqual(150, (int) $oldest->diffInSeconds(now()), 'A change waited too long to be published'.$where());
        }

        if ($tick % 30 === 0) {
            sitemapCacheStore()->flush();
            $raceNextRestore = true;
        }

        // Every frontend that receives reads this tick is crawled once; its other reads see the same local copy.
        $revisionBeforeReads = app(SitemapSnapshotStore::class)->publishedRevision();
        $targets = array_keys($servers);
        $random->shuffleArray($targets);
        $served['reads'] += $reads;
        $results = [];
        foreach (array_slice($targets, 0, min($reads, count($targets))) as $server) {
            $results[$server] = $crawl($server);
        }

        // A worker can publish during a failover restore; otherwise reads on one frontend must agree.
        $unpublished = app(SitemapSnapshotStore::class)->publishedRevision() === $revisionBeforeReads;

        if ($unpublished && $results !== []) {
            $server = array_rand($results);
            $this->assertSame($results[$server], $crawl($server), "Frontend {$server} served two reads differently".$where());
        }

        $settled = $unpublished && ! SitemapChange::hasPending() && DB::table('jobs')->count() === 0;

        if ($settled && count($results) === count($servers)) {
            $exercised['fresh checks']++;
            $expected = $expectedUrls();

            foreach ($results as $server => $urls) {
                $this->assertSame($expected, $urls, "Frontend {$server} served a stale sitemap".$where());
            }
        }
    }

    // Evening: writes stop, the queue drains and every server converges.
    for ($drain = 0; $drain < 20 && DB::table('jobs')->count() > 0; $drain++) {
        $this->travel(SimulatedTraffic::TICK_SECONDS)->seconds();
        $runWorkers();
    }

    $this->artisan('sitemap:recover')->assertSuccessful();
    $expected = $expectedUrls();
    foreach (array_keys($servers) as $server) {
        $this->assertSame($expected, $crawl($server), "Frontend {$server} did not converge".$where());
    }

    expect($exercised)->each->toBeGreaterThan(0)
        ->and($served['writes'])->toBeGreaterThan($users * SimulatedTraffic::WRITES_PER_USER * $ticks * 0.4)
        ->and($served['reads'])->toBeGreaterThan($users * SimulatedTraffic::READS_PER_USER * $ticks * 0.4)
        ->and(SitemapChange::hasPending())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('sitemap_builds')->count())->toBe(0)
        ->and(DB::table('sitemap_build_entries')->count())->toBe(0)
        ->and(DB::table('sitemap_staged_urls')->count())->toBe(0)
        ->and(DB::table('sitemap_urls')->where(fn ($query) => $query->whereNull('segment')->orWhere('segment', '<', 0))->count())->toBe(0);

    // No leftovers: the cache names the published publication, and only its files are stored.
    expect(app(SitemapSnapshotCache::class)->activePublicationId())->toEqual(app(SitemapSnapshotStore::class)->publishedPublication())
        ->and(storedSitemapFiles())->toBe(
            DB::table('sitemap_published_files')->pluck('hash')->merge(DB::table('sitemap_segments')->pluck('hash'))->unique()->sort()->values()->all(),
        );

    foreach ($servers as $directory) {
        $copies = File::directories($directory);
        expect(count($copies))->toBeLessThanOrEqual(2)
            ->and(array_filter($copies, static fn (string $copy): bool => str_starts_with(basename($copy), '.staging-')))->toBe([]);
    }

    // Workers fail only where the simulation crashed them; nothing else is reported.
    expect($reported)
        ->toBe(array_fill(0, $exercised['crashes'], SIMULATED_CRASH));
});
