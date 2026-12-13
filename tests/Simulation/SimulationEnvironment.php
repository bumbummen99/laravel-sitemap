<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Simulation;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use PDO;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SimulatedPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;

/**
 * The configuration every process of the multi-process simulation shares: frontends, workers,
 * the scheduler, authors and the test itself all use one database, queue and cache server,
 * like a production fleet. Only the local sitemap copy differs per frontend.
 */
final class SimulationEnvironment
{
    public const string CRASH = 'Simulated worker crash.';

    /** The next build that removes this file holds after reading its data, so the test can kill or freeze it. */
    public const string HOLD_TRIGGER = 'hold-next-build';

    /** A held build announces itself here and holds until the test removes its marker. */
    public const string BUILDING_DIRECTORY = 'building';

    public const string LOG_DIRECTORY = 'logs';

    /** The next build that removes this file crashes, so the test knows how many crashed. */
    public const string CRASH_TRIGGER = 'crash-next-build';

    /** The next build that removes this file pauses between committing and publishing, until the test removes FROZEN_PUBLICATION. */
    public const string FREEZE_TRIGGER = 'freeze-next-publication';

    /** Holds the id of the process frozen while it publishes. */
    public const string FROZEN_PUBLICATION = 'frozen-publication';

    /** Where this process's current build is: rendered, then staged in the cache, then committed. */
    private static ?string $buildStage = null;

    public static function configure(Application $app, string $runDirectory, string $localCopy, string $connection = 'mysql'): void
    {
        $app['config']->set([
            'database.default' => $connection,
            'database.redis.client' => 'phpredis',
            // Like FPM in production: a connection per request would exhaust the ephemeral ports,
            // and MySQL's connection limit during bursts of requests.
            'database.redis.options.persistent' => true,
            "database.connections.{$connection}.options.".PDO::ATTR_PERSISTENT => $connection === 'mysql',
            'database.redis.simulation' => [
                'host' => getenv('REDIS_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('REDIS_PORT') ?: 6379),
                'database' => 15,
            ],
            'cache.default' => 'simulation',
            'cache.stores.simulation' => self::usesRedis()
                ? ['driver' => 'redis', 'connection' => 'simulation', 'lock_connection' => 'simulation']
                : ['driver' => 'database', 'connection' => null, 'table' => 'cache', 'lock_table' => 'cache_locks'],
            'cache.prefix' => 'sitemap-simulation',
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'jobs',
                'queue' => 'default',
                // Short enough that a killed worker's job is retried within the run.
                'retry_after' => 10,
            ],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => $connection, 'table' => 'failed_jobs'],
            'logging.default' => 'simulation',
            'logging.channels.simulation' => [
                'driver' => 'single',
                'path' => $runDirectory.DIRECTORY_SEPARATOR.self::LOG_DIRECTORY.DIRECTORY_SEPARATOR.getmypid().'.log',
            ],
            'laravel-sitemap.generation' => 'queue',
            'laravel-sitemap.cache_store' => 'simulation',
            'laravel-sitemap.debounce' => 1,
            'laravel-sitemap.max_tags_per_sitemap' => 100,
            'laravel-sitemap.local_copy_path' => $localCopy,
            'filesystems.disks.simulation' => ['driver' => 'local', 'root' => $runDirectory.DIRECTORY_SEPARATOR.'files'],
            'laravel-sitemap.disk' => 'simulation',
            'laravel-sitemap.entries' => [SitemapTestEntry::class, SimulatedPostsEntry::class],
        ]);

        $app->instance(SimulatedPostsEntry::class, new SimulatedPostsEntry(
            static fn () => self::duringBuild($runDirectory),
        ));

        $app['events']->listen(QueryExecuted::class, static function (QueryExecuted $query): void {
            if (self::$buildStage === 'rendered' && str_starts_with(strtolower(ltrim($query->sql)), 'insert') && str_contains($query->sql, 'sitemap_snapshots')) {
                self::$buildStage = 'committing';
            }
        });
        // Freeze after the revision commits but before the cache pointer names it.
        $app['events']->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use ($runDirectory): void {
            if (self::$buildStage === 'committing' && $event->connection->transactionLevel() === 0) {
                self::$buildStage = null;
                self::beforePublishing($runDirectory);
            }
        });
    }

    public static function usesRedis(): bool
    {
        return getenv('SITEMAP_TEST_REDIS') === '1';
    }

    /** Crash or hold the build when the test asks for it, after it has read its data. */
    private static function duringBuild(string $runDirectory): void
    {
        self::$buildStage = 'rendered';

        if (@unlink($runDirectory.DIRECTORY_SEPARATOR.self::HOLD_TRIGGER)) {
            self::hold($runDirectory.DIRECTORY_SEPARATOR.self::BUILDING_DIRECTORY.DIRECTORY_SEPARATOR.getmypid());
        }

        if (@unlink($runDirectory.DIRECTORY_SEPARATOR.self::CRASH_TRIGGER)) {
            throw new RuntimeException(self::CRASH);
        }
    }

    /** Wait for the test to kill, freeze or release this build by removing its marker. */
    private static function hold(string $marker): void
    {
        if (file_put_contents($marker, '') === false) {
            throw new RuntimeException('Unable to announce the held build.');
        }

        for ($waited = 0; file_exists($marker); $waited++) {
            if ($waited >= 3000) {
                @unlink($marker);

                throw new RuntimeException('The test never released the held build.');
            }

            usleep(20_000);
        }
    }

    /**
     * Pause a build that has committed its revision but not switched the sitemap over yet, so
     * the test can let a newer build publish first.
     */
    private static function beforePublishing(string $runDirectory): void
    {
        if (! @unlink($runDirectory.DIRECTORY_SEPARATOR.self::FREEZE_TRIGGER)) {
            return;
        }

        $frozen = $runDirectory.DIRECTORY_SEPARATOR.self::FROZEN_PUBLICATION;

        if (file_put_contents($frozen, (string) getmypid()) === false) {
            throw new RuntimeException('Unable to announce the frozen publication.');
        }

        for ($waited = 0; file_exists($frozen); $waited++) {
            if ($waited >= 3000) {
                throw new RuntimeException('The test never released the frozen publication.');
            }

            usleep(20_000);
        }
    }
}
