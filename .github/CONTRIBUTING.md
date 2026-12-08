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

- `SitemapChanges::record()` advances the affected page revisions and records a
  rebuild request in the same database transaction. It dispatches only after commit.
- `PageModification` owns page revision queries. `SitemapRebuild` owns request
  revisions and decides whether work is pending or can be marked complete.
- `GenerateSitemap` uses page revisions for incremental changes and the full
  rebuild revision for explicit refreshes. Laravel injects its services when the
  job runs, so they aren't part of the queued payload. `SitemapSnapshotStore`
  uses the same database connection for its transaction, manifest, and results.
  It commits changes only after XML assembly succeeds. The job then updates the
  runtime cache and completes the request only if no newer request arrived.
- On a cold cache, the HTTP route and recovery command use the published
  manifest and its stored rendering options, not the current entry configuration.
  `SitemapSnapshotCache` owns cached XML and the lock shared by generation and
  restoration.

## Tests

Run all tests:

```bash
composer test
```

CI runs lint and type coverage once on PHP 8.5 and Laravel 13 with Pest 5
and type-coverage plugin 5.0.1 or newer, which includes the cache-locking fix.
PHPStan and the test suite still run across the full compatibility matrix.
The type-coverage threshold remains 100%.

Test rendering rules directly with configured entries, without running the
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
