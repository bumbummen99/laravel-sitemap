---
name: laravel-sitemap-development
description: >
  Configure and apply the Laravel Sitemap package in Laravel applications.
license: MIT
metadata:
  author: Patrick Henninger
---

# Laravel Sitemap

Use this skill when a Laravel application needs to integrate the Laravel Sitemap package.

## Primary Goal

- apply the `skyraptor/laravel-sitemap` package's public API in the smallest correct way

## Workflow

### 1. Inspect the Laravel app context

- confirm the app is a Laravel project
- inspect the target code paths where the package should be applied

### 2. Configure entries and tracking

- Publish the config with `laravel-sitemap-config` and the migrations with `laravel-sitemap-migrations`, then run `php artisan migrate`.
- Register `SkyRaptor\LaravelSitemap\Entries\SitemapEntry` classes for fixed URLs, or `SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry` classes for one URL per model, in `laravel-sitemap.entries`.
- If an entry needs its own base class, implement `SkyRaptor\LaravelSitemap\Contracts\SitemapEntry` directly. For automatic tracking, use `Contracts\TrackedSitemapEntry` with `Concerns\TracksSitemapEntryChanges`.
- For dynamic entries, implement `query(): Builder`; it is read in chunks of 1,000. Each URL uses that model's `updated_at` as `lastmod`; override `lastModificationDateFor(Model $model)` for another date. Unknown dates omit `lastmod`, and the package never invents one. For static content, override `getLastModificationDate()` and return your own baseline date. Models implementing Spatie's `Sitemapable` are mapped automatically; otherwise implement `getUrlForModel(Model $model)`.
- Use Spatie `Url` tags from `Sitemapable::toSitemapTag()` or override `customizeUrl(Url $url, ?Model $model)` to add image, video, news, or alternate-language tags. Set `stylesheet_url` for XML styling. `max_tags_per_sitemap` defaults to 50,000 and `max_bytes_per_sitemap` to 50,000,000 bytes; either limit splits larger sitemaps into an index and numbered `/sitemap_N.xml` children. A fragment or index that exceeds the byte limit fails the build while preserving the previous publication.
- Override `modificationPage()` and `trackedModels()` on entries that should rebuild when models change. Add `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges` to those models; it tracks `created`, `updated`, and `deleted` inside transactions and wraps saves and deletes automatically. Override `trackedModelQueries()` for constrained cold-start dates on fixed URLs or `shouldTrackModelChange()` to filter model events.
- For Spatie Settings, explicitly enable `settings_integration` and return the settings classes from `trackedSettings()` on the entry. Those classes implement `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings` to save and record changes in one transaction. Use Spatie's database repository on Laravel's default connection, even with a custom settings property model.
- For application-specific media events, override `usesMedia()` on entries with a modification page and call `SkyRaptor\LaravelSitemap\Facades\LaravelSitemap::mediaChanged($id)` after the media change.

### 3. Operate generation

- `generation` defaults to `auto`: builds run on a queue worker, or in the next sitemap request when the default queue connection is `sync`. Force `queue` or `request` when needed; request mode needs no worker but each full rebuild must fit in a web request. Changes recorded during a build do not discard it: the build publishes what it rendered and the newer changes stay pending for the next build.
- After deployment run `sitemap:generate`.
- Schedule `sitemap:recover` every minute. In queue mode keep queue workers and the scheduler running. Publishing removes superseded cache publications immediately; recovery also removes those staged over an hour ago by killed builds. Each build consumes up to 50,000 of the oldest recorded changes plus the later ones they supersede (repeated changes of the same model or page), and a queued job keeps building until the backlog is gone or half its timeout has passed. A larger backlog is published by consecutive builds, oldest first, and sitemap responses are marked uncacheable while changes are pending. Outdated entries render in chunks of 1,000 models that every free worker leases in parallel, with at most one queued render job per entry, so a single large entry needs no splitting; run several workers to spread a full render. Requests for a missing or outdated sitemap queue at most one build until a build job finds nothing left to do, however many arrive before or during it.
- Use Redis or the `database` cache store on Vapor. XML cache values are at most 256 KiB; the separate manifest grows with file count. Cached files are immutable, keyed by content hash and shared between publications, so unchanged files are never uploaded again; a publication is activated only after the durable build commits.
- Each web server or container keeps a local copy of the active sitemap (`local_copy`, default `storage/framework/sitemap`). Warm requests read only a small cache pointer plus a local file. Only the requested file is fetched from a new cached publication, with no manual invalidation. Keep `local_copy.path` `null` on Vapor so it resolves to `/tmp` storage at runtime. Set `local_copy.enabled` to `false` to skip persistent local copies, not temporary streaming files. A non-writable local-copy directory is reported, and requests fall back to the cache.
- Share the configured lock-capable cache, default lock-capable cache, and default database among processes. Read page revisions and dynamic entry queries from the primary database, not a lagging replica.
- Tracked changes re-render only entries associated with their modification page; for an `EloquentSitemapEntry`, only the changed models' URLs (override `urlsByItem()`, not the final `urls()`; a custom `KeyedSitemapEntry` also implements `itemKeyAfter()` so full renders split into chunks). Only child sitemaps whose URLs changed are re-assembled, and each index `lastmod` is when that child last changed. A full build that produces identical files publishes nothing new. `sitemap:generate` or `SitemapChanges::requestFullRebuild()` forces all entries to refresh. In queue mode, saves share one queued build delayed by `debounce` seconds (default 10, `0` disables), so bursts of writes build once. Recording a change only appends to a log, so concurrent writes to the same page don't contend on a shared row (the database's own writer limits, such as SQLite's single writer, still apply).
- Rendered URL fragments (`sitemap_urls`) and the published files (`sitemap_published_files`, content-addressed in `sitemap_file_chunks`) are durable in the database. A cold runtime cache restores the published sitemap at any point of a running build without querying application models, with concurrent cold requests sharing one restore. If a restore lock remains held for five seconds, the request returns a retryable HTTP 503 instead of duplicating database work. `sitemap:recover` repairs a mismatched cache revision or missing XML chunk; run it after restoring a database backup. Queue-mode job retries and request-mode reads also repair a cache publication that failed after its build committed; database-check errors are reported while still serving a warm cached sitemap.
- Generation, recovery and HTTP use disk-backed streams. Provide writable PHP temporary storage for entry records, XML and concurrent work as well as local copies (files left by killed processes are removed after an hour); increase Vapor's temporary-storage allowance when necessary. Memory grows only with the file manifest and the largest URL fragment; custom entries should yield tags, not collect them. Avoid response-buffering middleware and test production memory/disk/time limits.
- Sitemap responses send `Cache-Control: public` with a content `ETag` and answer matching `If-None-Match` requests with `304`. Tune `http_cache.max_age`, `stale_while_revalidate` and `stale_if_error` (seconds; defaults 60, 60 and 86400). Normally clients see a new publication within `max_age + stale_while_revalidate`; during origin errors caches may serve the old one for up to `max_age + stale_if_error`, so lower all three to bound staleness. Put a CDN or reverse proxy in front of the sitemap routes for heavy bot traffic. The 503 and 404 responses send `no-store`. In queue mode, while a committed change is not yet published, responses send `no-cache` so clients revalidate until the update appears.

## Rules, References, and Templates

Read before executing:

- See the package README for configuration, cache and operational limitations.

## Examples

- Call `SkyRaptor\LaravelSitemap\Services\SitemapChanges::record(['blog'])` inside a database transaction for a bulk change that bypasses model events; prefer `SitemapChanges::recordKeys(['blog'], Post::class, $ids)` when the changed keys are known, so only their URLs are re-rendered.
- Override `outdatedItemKeys(string $model, array $keys)` on an `EloquentSitemapEntry` to map changes of related models (e.g. a category) to the listed model keys they affect.
- Use an `EloquentSitemapEntry` for per-record URLs such as published blog posts; keep its query filtered to records that should appear in the sitemap.

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not assume storage writes and media events are atomic or that bulk and muted events are tracked automatically
