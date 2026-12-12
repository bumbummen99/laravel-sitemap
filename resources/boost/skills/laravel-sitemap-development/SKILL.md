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

- Publish the config with `laravel-sitemap-config`, then run `php artisan migrate`. Apps keeping migrations previously published under different filenames should set `load_migrations` to `false` and copy only new migration files.
- Register `SkyRaptor\LaravelSitemap\Entries\SitemapEntry` classes for fixed URLs, or `SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry` classes for one URL per model, in `laravel-sitemap.entries`.
- If an entry needs its own base class, implement `SkyRaptor\LaravelSitemap\Contracts\SitemapEntry` directly. For automatic tracking, use `Contracts\TrackedSitemapEntry` with `Concerns\TracksSitemapEntryChanges`.
- For dynamic entries, implement `query(): Builder`. Each URL uses that model's `updated_at` as `lastmod`; override `lastModificationDateFor(Model $model)` for another date. Unknown dates omit `lastmod`, and the package never invents one. For static content, override `getLastModificationDate()` and return your own baseline date. Models implementing Spatie's `Sitemapable` are mapped automatically; otherwise implement `getUrlForModel(Model $model)`.
- Use Spatie `Url` tags from `Sitemapable::toSitemapTag()` or override `customizeUrl(Url $url, ?Model $model)` to add image, video, news, or alternate-language tags. Set `stylesheet_url` for XML styling. `max_tags_per_sitemap` (default 50,000) and `max_bytes_per_sitemap` (default 50,000,000) split larger sitemaps into an index and numbered `/sitemap_N.xml` children.
- Override `modificationPage()` and `trackedModels()` on entries that should rebuild when models change. Model events are tracked automatically. Use an explicit transaction or the optional `TracksSitemapChanges` trait when writes and sitemap records must be atomic. Override `trackedModelQueries()` for constrained cold-start dates on fixed URLs or `shouldTrackModelChange()` to filter model events. Use `shared.models` and `shared.settings` for dependencies across fixed URLs.
- For Spatie Settings, enable `settings_integration` and return the settings classes from `trackedSettings()` on the entry. Those classes implement `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings`.
- Override `usesMedia()` on entries with a modification page. Set `media_owner` to the Spatie media owner model to batch its events automatically. For other media sources call `SkyRaptor\LaravelSitemap\Facades\LaravelSitemap::mediaChanged($id)` after the media change.

### 3. Configure the cache and generation

- Set `laravel-sitemap.cache_store` to a cache store shared by all web, worker and scheduler processes that supports atomic locks. The default is `redis`; apps without Redis must change it (the `database` store also works, including on Vapor).
- All processes must also share a lock-capable default cache store and the default database connection. Read page revisions and entry queries from the primary database, not a lagging replica.
- `generation` defaults to `auto`: builds run on a queue worker, or in the next sitemap request when the default queue connection is `sync`. Force `queue` or `request` when needed; request mode needs no worker but each full rebuild must fit in a web request.
- In queue mode, keep queue workers and the scheduler running. Saves share one queued build delayed by `debounce` seconds (default 10, `0` disables).
- After deployment run `sitemap:generate --deployment`. It re-renders fixed entries and skips entries listing models unless their code fingerprint (entry and model source, routes, `app.url`, Composer packages) changed, so it never reads every model. Implement `FingerprintedSitemapEntry::sitemapFingerprint()` when URLs depend on other values, such as configuration. Enable `deployment_baseline` to fall back to the deployment date for fixed URLs without a recorded modification. Schedule `sitemap:recover` every minute; also run it after restoring a database backup.
- Each web server keeps a local copy of the active sitemap (`local_copy.enabled`, `local_copy.path`, default `storage/framework/sitemap`). Keep `local_copy.path` `null` on Vapor so it resolves to temporary storage.
- Generation and HTTP use disk-backed streams, so provide writable PHP temporary storage. Custom entries should yield tags instead of collecting them, and the app should avoid response-buffering middleware on the sitemap routes.
- Sitemap responses send `Cache-Control: public` with an `ETag` and answer matching `If-None-Match` requests with `304`. Tune `http_cache.max_age`, `stale_while_revalidate` and `stale_if_error` (seconds; defaults 60, 60 and 86400) and put a CDN in front of the sitemap routes for heavy bot traffic.

## Rules, References, and Templates

Read before executing:

- See `config/laravel-sitemap.php` for every option and the package README for deployment, cache and operational limitations.

## Examples

- Call `SkyRaptor\LaravelSitemap\Facades\LaravelSitemap::modelsChanged(Post::class, $ids)` inside a database transaction for bulk changes that bypass model events. Omit the IDs to refresh all entries tracking the model.
- Add `SkyRaptor\LaravelSitemap\Concerns\TracksFilamentReordering` to Filament pages or relation managers with reorderable tables; reordering bypasses model events. Override `recordSitemapReordering(array $order)` when only specific pages depend on the order.
- Call `SitemapChanges::requestFullRebuild()` (or run `sitemap:generate`) to refresh every entry.
- Call `SitemapChanges::requestEntryRebuild([BlogPosts::class])` (or run `sitemap:generate --entry=...`) to re-render specific entries without changing page dates.
- Override `outdatedItemKeys(string $model, array $keys)` on an `EloquentSitemapEntry` to map changes of related models (e.g. a category) to the listed model keys they affect.
- Use an `EloquentSitemapEntry` for per-record URLs such as published blog posts; keep its query filtered to records that should appear in the sitemap.

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not assume storage writes and media events are atomic or that bulk and muted events are tracked automatically
- do not leave `cache_store` at `redis` on an app without a Redis server
