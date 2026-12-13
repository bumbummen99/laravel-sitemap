# Contribution Guide

Thank you for considering contributing to Laravel Sitemap! Please review the following guidelines before submitting a pull request.

For significant changes, please open an issue first so we can discuss the approach.

## Process

1. Fork the project
2. Create a new branch
3. Code, test, commit, and push
4. Open a pull request detailing your changes

## Guidelines

- Ensure the coding style passes by running `composer lint`.
- Send a coherent commit history, making sure each commit in your pull request is meaningful.
- You may need to [rebase](https://git-scm.com/book/en/v2/Git-Branching-Rebasing) to avoid merge conflicts.
- Please remember that we follow [SemVer](http://semver.org/).

## Setup

Clone your fork, then install the dev dependencies:

```bash
composer install
```

The devcontainers in `.devcontainer` (one per supported PHP version) start their own
MySQL 8.4 and Redis 7 next to the workspace, like the CI MySQL job, and set the
`DB_*` and `REDIS_*` variables that point to them. `docker-compose.base.yml` defines
the services; each version's `docker-compose.yml` only sets `PHP_VERSION`.

### Optional Filament Media Library tests

The Filament Media Library integration needs the commercial
`ralphjsmit/laravel-filament-media-library` package, so it is not part of the default dev
dependencies. Its tests are skipped and PHPStan skips `src/Integrations/FilamentMediaLibrary`
while the package is missing. With a license, add your credentials for `satis.ralphjsmit.com`
to a git-ignored `auth.json`, then install it temporarily:

```bash
composer config repositories.ralphjsmit composer https://satis.ralphjsmit.com
composer config --no-plugins allow-plugins.ralphjsmit/packages false
composer require --dev "ralphjsmit/laravel-filament-media-library:^4.1" -W
vendor/bin/pest tests/Feature/FilamentMediaLibraryTest.php --fail-on-skipped
```

Revert the `composer.json` changes before committing. CI runs these tests in a separate job
when the `COMPOSER_AUTH` repository secret is set.

## Lint

Lint your code:

```bash
composer lint
```

## Rebuild lifecycle

1. **Record the change.** The `TracksSitemapChanges` model concern listens for
   creates, updates, and deletes and maps them to pages through the configured
   entries. The provider does not resolve entries when Laravel boots.
   `SitemapChanges::record()` advances those page revisions and records a
   pending rebuild in the same database transaction.
   An empty page list does nothing; `requestFullRebuild()` advances the full
   rebuild revision. In queue mode the `GenerateSitemap` job is dispatched only
   after commit; in request mode nothing is dispatched (see `GenerationMode`).
2. **Render stale entries.** `SitemapGenerator` takes the generation lock and
   compares the snapshot's full-rebuild revision and each entry's source
   revision with the current ones. Entries supply their own dates; an unknown
   date (`null`) omits `lastmod`. `SitemapRenderer` renders each yielded URL once
   using Spatie's tag view and returns an immutable `RenderedEntry`. The
   `SitemapEntryResult` and `SitemapSnapshot` models own how fragments and the
   manifest are encoded and parsed.
3. **Commit and publish the snapshot.** The generator assembles changed
   files and `DurableSitemapFiles` stores them once per content hash on the
   configured filesystem `disk` before the publication transaction, so a rendering or storage failure leaves the
   previous snapshot intact and a retry resumes without rendering again.
   Under the snapshot row lock, `SitemapSnapshotStore` saves changed URL
   fragments, the published file list and a manifest containing entry order,
   render options and a new `PublicationId`. After the commit,
   `SitemapSnapshotCache::reconcile()` points the small cache pointer at it.
   A newer request recorded during rendering prevents the stale build from
   committing; the previous publication remains available meanwhile.
4. **Serve the publication.** `SitemapReader` resolves a requested file in two
   steps. A warm read fetches only the cache pointer and reads the file from
   `LocalSitemapCopy`, this server's copy of immutable publications keyed by
   publication ID. Otherwise it reads the file list from the database and only
   the requested file from the disk, verified against its hash and size, and installs it locally by
   renaming a complete staging directory, so readers never see partial files.
   The cache holds no XML. Pointer writes happen only while the snapshot row is
   locked, so a cold read that repairs a stale pointer can never replace a
   newer build's pointer. Pointer repairs and local installs are best-effort,
   so a cache or disk that rejects them does not fail the read. Warm reads
   cannot detect a cache swapped for one holding an older pointer, so
   `sitemap:recover` calls `SitemapSnapshotCache::reconcile()`. Keep durable
   state in the database: the cache may be flushed at any time. In request
   mode, the controller checks for pending changes and calls
   `SitemapGenerator::tryGenerate()` first, falling back to the last
   publication while another build runs or if the build fails.

The build only needs the `SitemapEntry` contract. Sources that also track
model, settings, or media changes implement `TrackedSitemapEntry`; the
`TracksSitemapEntryChanges` concern supplies the default tracking behavior.

### Revisioned caches

Page cache keys identify both the page and its revision. Tracked settings use
Spatie's regular cache events, with a cache that checks the revision captured
before settings were loaded. The `TracksSitemapSettings` concern saves the
settings and records the affected pages in one transaction on Laravel's
default connection. The next read fills the cache. Neither cache shares
values read inside a transaction.

## Tests

Run all tests:

```bash
composer test
```

CI runs lint and type coverage once on PHP 8.5 and Laravel 13 with Pest 5
and type-coverage plugin 5.0.1 or newer, which includes the cache-locking fix.
PHPStan and the test suite still run across the full compatibility matrix.
On Windows, CI uses `composer analyse -- --configuration=phpstan.windows.neon.dist`
to limit PHPStan to one worker, avoiding concurrent writes to Testbench's shared
service manifest. Linux analysis remains parallel. This is a temporary workaround
that can be removed once the upstream Larastan fix is released (see the note in
`phpstan.windows.neon.dist`).
The type-coverage threshold remains 100%. Separate jobs run the full test suite serially
against Laravel 13 with MySQL 8.4 and Redis, and with PostgreSQL 17.

Test rendering rules directly with entry objects, without running the
queue or loading sitemap tables. For lifecycle tests, assert publication through
the HTTP routes and pending work through `sitemap:recover`. Use configured entry
fixtures to simulate a source change while a build runs and Laravel cache events
to simulate publication during a cache miss. To verify that a server serves
from its local copy, serve the XML with the database unavailable. Verify change tracking through
cache freshness and recovery rather than revision column values. Assert database
details directly only when testing a persistence guarantee. To test restore
consistency, commit a rebuild from a second SQLite connection during the HTTP
read and assert that the response matches a complete publication. For XML
assembly failures, use a failing sitemap index view composer and verify the old
publication both before and after cache eviction.

To run the full suite against MySQL and Redis, as the MySQL job does, use the
devcontainer or set the `DB_*` and `REDIS_HOST` variables yourself:

```bash
composer test:mysql
```

To run it against PostgreSQL, as the PostgreSQL job does, set the `DB_*` variables to a
PostgreSQL server and use:

```bash
composer test:pgsql
```

Both run serially and drop every table in the configured database, so point them
only at a throwaway database.

### Simulations

`tests/Feature/HighTrafficSimulationTest.php` interleaves requests, builds and
failures inside one process, using simulated time. Its traffic comes from one
million concurrent users by default. Every write is applied and records its own
change, while each frontend that receives reads is crawled once per tick.
A seed makes each run repeatable. Set `SITEMAP_SIMULATION_SEED` to replay a run,
`SITEMAP_SIMULATION_SCALE` to make it longer and `SITEMAP_SIMULATION_USERS`
(at least 1,000,000) to raise the traffic.

`tests/Feature/MultiProcessSimulationTest.php` runs a real fleet of separate
processes against one MySQL and one cache server. The fleet has `php -S` frontends,
`queue:work` workers, a scheduler that runs `sitemap:recover`, authors that change
posts and a crawler that reads every frontend concurrently. Authors and crawler run
in real time at the rates `SITEMAP_SIMULATION_USERS` implies, one million users by
default. While they run, the test kills, freezes and crashes builds, loses the
cache and a server's local copy, adds a frontend and deploys. Each event follows as
soon as the fleet has recovered from the previous one, so the run never waits
longer than recovery takes. The crawler checks every response, and the test then
checks that the fleet converges on the database without leftover data. The test
needs the `pcntl` extension and runs only in the MySQL job. With
`SITEMAP_TEST_REDIS=1` the shared cache is Redis; otherwise it is Laravel's
database cache store. CI runs it with both.

```bash
SITEMAP_SIMULATION_REPORT=1 composer test:mysql -- tests/Feature/MultiProcessSimulationTest.php
```

`SITEMAP_SIMULATION_SECONDS` keeps the fleet busy for at least that many seconds,
to soak it after the events. `SITEMAP_SIMULATION_REPORT=1` prints what happened
during the run, including the achieved and target write and read rates. Each
frontend request boots a fresh app, so the frontends' capacity can limit the
achieved read rate below the target. A killed build holds the generation lock
until it expires, two minutes in production, so the test releases that lock
itself.

For local PHP 8.3 or Pest 4 compatibility testing, run the checks without type
coverage instead of `composer test`:

```bash
composer analyse
composer lint:check
composer test:unit
```
