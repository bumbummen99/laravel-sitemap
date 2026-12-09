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
   revision with the current ones. It passes one immutable deployment timestamp
   to the entries it renders. `SitemapRenderer` renders each yielded URL once
   using Spatie's tag view and returns an immutable `RenderedEntry`. The
   `SitemapEntryResult` and `SitemapSnapshot` models own how fragments and the
   manifest are encoded and parsed.
3. **Commit and publish the snapshot.** The generator assembles and stages the
   XML payload in cache before starting the publication transaction, so a
   rendering or payload-cache failure leaves the previous snapshot intact.
   Under the rebuild-state lock,
   `SitemapSnapshotStore` saves changed URL fragments and a manifest containing
   entry order, render options, the full-rebuild revision, and a snapshot
   revision that every build advances. The same transaction switches a small
   cache pointer (`{revision, publication_id}`) to the staged XML and marks the
   request complete. A newer request recorded during rendering prevents the
   stale build from committing or publishing; the previous publication remains
   available while the newer request stays pending. Candidate fragments are
   staged separately, so a pointer-write failure rolls back publication without
   losing the rendered work; a retry can reuse those fragments.
4. **Serve the publication.** `SitemapReader` resolves a requested file through
   three tiers. A warm read fetches only the cache pointer and reads the file
   from `LocalSitemapCopy`, this server's copy of immutable publications keyed by
   publication ID. A server that has not seen the publication fetches the
   payload once and installs it by renaming a complete staging directory, so
   readers never see partial files and no file locks are needed. On a cache
   miss, `SitemapSnapshotCache` rechecks the cache before asking the snapshot
   store to restore the XML without querying application models. It warms the
   cache only while the snapshot is locked at the revision it restored, so a
   cold read can never replace a newer build's pointer; the generation lock
   only keeps concurrent cold readers from warming twice. Warming and local
   installs are best-effort, so a cache or disk that rejects the XML does not
   fail the read. Warm reads cannot detect a cache swapped for one holding an
   older pointer, so `sitemap:recover` calls `SitemapSnapshotCache::reconcile()`,
   which compares the pointer revision with the snapshot and re-warms when it
   is behind. Keep durable state, such as the deployment timestamp, in the
   database: the cache may be flushed at any time. In request mode, the controller checks for pending changes
   and calls `SitemapGenerator::tryGenerate()` first, falling back to the last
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
The type-coverage threshold remains 100%. A separate MySQL 8 job runs the full
test suite serially against Laravel 13.

Test rendering rules directly with entry objects, without running the
queue or loading sitemap tables. For lifecycle tests, assert publication through
the HTTP routes and pending work through `sitemap:recover`. Use configured entry
fixtures to simulate a source change while a build runs and Laravel cache events
to simulate publication during a cache miss. To verify that recovery warms the
cache, serve the XML with the database unavailable. Verify change tracking through
cache freshness and recovery rather than revision column values. Assert database
details directly only when testing a persistence guarantee. To test restore
consistency, commit a rebuild from a second SQLite connection during the HTTP
read and assert that the response matches a complete publication. For XML
assembly failures, use a failing sitemap index view composer and verify the old
publication both before and after cache eviction.

For local PHP 8.3 or Pest 4 compatibility testing, run the checks without type
coverage instead of `composer test`:

```bash
composer analyse
composer lint:check
composer test:unit
```
