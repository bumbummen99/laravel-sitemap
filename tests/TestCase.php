<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use LogicException;
use Orchestra\Testbench\TestCase as Orchestra;
use SkyRaptor\LaravelSitemap\Providers\LaravelSitemapServiceProvider;
use Spatie\Sitemap\SitemapServiceProvider;
use Symfony\Component\HttpFoundation\StreamedResponse;

abstract class TestCase extends Orchestra
{
    protected string $localSitemapPath;

    protected string $sitemapDiskPath;

    protected function defineEnvironment($app): void
    {
        // Testbench's default queue is sync; most tests exercise the queued workflow explicitly.
        $app['config']->set('laravel-sitemap.generation', 'queue');

        // Isolate each test's local copies: snapshot revisions and publications restart with the database.
        $this->localSitemapPath = __DIR__.DIRECTORY_SEPARATOR.'.sitemap-'.bin2hex(random_bytes(8));
        $app['config']->set('laravel-sitemap.local_copy_path', $this->localSitemapPath);
        $this->sitemapDiskPath = __DIR__.DIRECTORY_SEPARATOR.'.sitemap-'.bin2hex(random_bytes(8));
        $app['config']->set('filesystems.disks.sitemap-test', ['driver' => 'local', 'root' => $this->sitemapDiskPath]);
        $app['config']->set('laravel-sitemap.disk', 'sitemap-test');

        $server = self::serverDatabase();

        if ($server !== null) {
            $app['config']->set('database.connections.testing', $app['config']->get("database.connections.{$server}"));
            $app['config']->set('database.default', 'testing');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (self::serverDatabase() !== null) {
            DB::connection('testing')->getSchemaBuilder()->dropAllTables();
        }
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach ([$this->localSitemapPath ?? null, $this->sitemapDiskPath ?? null] as $path) {
                if ($path === null || dirname($path) !== __DIR__ || preg_match('/\A\.sitemap-[a-f0-9]{16}\z/', basename($path)) !== 1) {
                    continue;
                }

                $files = new Filesystem;

                if (is_link($path) || is_file($path)) {
                    $files->delete($path);
                } else {
                    $files->deleteDirectory($path);
                }
            }
        }
    }

    /** The database server connection the suite runs against instead of SQLite, from SITEMAP_TEST_DATABASE. */
    public static function serverDatabase(): ?string
    {
        $database = getenv('SITEMAP_TEST_DATABASE');

        return match ($database) {
            false, '' => null,
            'mysql', 'pgsql' => $database,
            default => throw new LogicException("SITEMAP_TEST_DATABASE must be mysql or pgsql, [{$database}] given."),
        };
    }

    protected function getPackageProviders($app): array
    {
        return [
            SitemapServiceProvider::class,
            LaravelSitemapServiceProvider::class,
        ];
    }

    protected function createTestResponse($response, $request): TestResponse
    {
        // Buffer only in the HTTP test harness so existing content assertions can inspect streams.
        if ($response instanceof StreamedResponse) {
            ob_start();

            try {
                $response->sendContent();
                $content = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }

            $buffered = new Response($content, $response->getStatusCode());
            $buffered->headers = clone $response->headers;
            $response = $buffered;
        }

        return parent::createTestResponse($response, $request);
    }

    protected function loadSitemapMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function createTestModelsTable(): void
    {
        Schema::create('sitemap_test_models', function (Blueprint $table): void {
            $table->id();
            $table->boolean('published')->default(true);
            $table->unsignedInteger('views')->default(0);
            $table->timestamps();
        });
    }
}
