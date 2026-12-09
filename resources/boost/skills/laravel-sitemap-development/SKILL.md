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

- `generation` defaults to `auto`: builds run on a queue worker, or in the next sitemap request when the default queue connection is `sync`. Force `queue` or `request` when needed; request mode needs no worker but each full rebuild must fit in a web request. Superseded builds leave the latest request pending and do not replace the previous publication.
- After deployment run `sitemap:generate`.
- Schedule `sitemap:recover` every minute. In queue mode keep queue workers and the scheduler running.
- The sitemap cache store must accept the whole sitemap XML as one value. On Laravel Vapor, do not use the DynamoDB cache (400 KB item limit); use Redis or the `database` cache store.
- Each web server or container keeps a local copy of the active sitemap (`local_copy`, default `storage/framework/sitemap`). Warm requests read only a small cache pointer plus a local file. A new publication is fetched from the cache once per server, with no manual invalidation. Keep `local_copy.path` `null` on Vapor so it resolves to `/tmp` storage at runtime. Set `local_copy.enabled` to `false` only if local disk must not be used. A non-writable directory is reported, and requests fall back to the cache.
- Share the configured lock-capable cache, default lock-capable cache, and default database among processes. Read page revisions and dynamic entry queries from the primary database, not a lagging replica.
- Tracked changes recompute only entries associated with their modification page. `sitemap:generate` or `SitemapChanges::requestFullRebuild()` forces all entries to refresh.
- Generated entry results and the published manifest are durable in the database. A cold runtime cache restores the previous sitemap without querying application models, with concurrent cold requests sharing one restore. If a restore lock remains held for five seconds, the request returns a retryable HTTP 503 instead of duplicating database work. `sitemap:recover` repairs a mismatched cache revision or missing XML payload; run it after restoring a database backup. Request mode also repairs a stale cache publication on the next request; if the database check fails, it reports the exception and still serves a warm cached sitemap. For large sitemaps, test generation and cold recovery against your production memory limits and provide a writable PHP temporary directory.
- Sitemap responses send `Cache-Control: public` with a content `ETag` and answer matching `If-None-Match` requests with `304`. Tune `http_cache.max_age`, `stale_while_revalidate` and `stale_if_error` (seconds; defaults 60, 60 and 86400). Normally clients see a new publication within `max_age + stale_while_revalidate`; during origin errors caches may serve the old one for up to `max_age + stale_if_error`, so lower all three to bound staleness. Put a CDN or reverse proxy in front of the sitemap routes for heavy bot traffic. The 503 and 404 responses send `no-store`.

## Rules, References, and Templates

Read before executing:

- See the package README for configuration, cache and operational limitations.

## Examples

- Call `SkyRaptor\LaravelSitemap\Services\SitemapChanges::record(['blog'])` inside a database transaction for a bulk change that bypasses model events.
- Use an `EloquentSitemapEntry` for per-record URLs such as published blog posts; keep its query filtered to records that should appear in the sitemap.

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not assume storage writes and media events are atomic or that bulk and muted events are tracked automatically
