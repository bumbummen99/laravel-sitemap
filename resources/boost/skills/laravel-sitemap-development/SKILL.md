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
- If an entry needs its own base class, implement `SkyRaptor\LaravelSitemap\Contracts\SitemapEntry` directly. To declare change strategies, implement `Contracts\HasChangeStrategies` with `Concerns\TracksSitemapEntryChanges`.
- For dynamic entries, implement `query(): Builder`. Each URL uses that model's `updated_at` as `lastmod`; override `lastModificationDateFor(Model $model)` for another date. Unknown dates omit `lastmod`, and the package never invents one. For static content, override `getLastModificationDate()` and return your own baseline date. Models implementing Spatie's `Sitemapable` are mapped automatically; otherwise implement `getUrlForModel(Model $model)`.
- Entries declare every dependency as `ChangeStrategy` objects returned from `changeStrategies()`. Deployment strategies are for content shipped with code: `StaticTimestamp`, `FileModificationTime`, and `FileContentHash`; `sitemap:generate --deployment` checks them and applies their latest known date to every URL. A file hash's first observed value and each later change use detection time as `lastmod`; migrate the new `sitemap_artifact_states` table. Never poll app data at deployment; use model events for it.
- Use `EloquentModelChanges([Post::class])` for model changes. It updates only affected model URLs by default; set `wholeEntry: true` when model changes affect every URL, and pass `when: fn (Model $model, string $event): bool` to ignore some model events. Model, settings and media strategies require `modificationPage()`.
- Use Spatie `Url` tags from `Sitemapable::toSitemapTag()` or override `customizeUrl(Url $url, ?Model $model)` to add image, video, news, or alternate-language tags. Set `stylesheet_url` for XML styling. `max_tags_per_sitemap` (default 50,000) and `max_bytes_per_sitemap` (default 50,000,000) split larger sitemaps into an index and numbered `/sitemap_N.xml` children.
- To split by your own rule (e.g. posts per day), set `public ?string $sitemapGroup = 'pages';` on an entry or override `sitemapGroupFor(Model $model): ?string` on an `EloquentSitemapEntry`, e.g. `'posts-'.$model->published_at->format('Y-m-d')`. Groups are served as `/sitemap-{group}.xml` (with `_1`, `_2` parts beyond the size limits). Use lowercase slugs (letters, digits, dashes; max 64) derived from stable values. Custom entries implement `GroupedSitemapEntry::sitemapGroup(Url $url)`.
- Model events are tracked automatically for the models of an entry's `EloquentModelChanges`. Use an explicit transaction or the optional `TracksSitemapChanges` trait when writes and sitemap records must be atomic. Override `trackedModelQueries()` for constrained cold-start dates on fixed URLs. Use `shared.models` and `shared.settings` for dependencies across fixed URLs.
- For Spatie Settings, enable `settings_integration` and return `new SettingsChanges([SiteSettings::class])` from the entry's `changeStrategies()`. Those classes implement `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings`.
- Media tracking is optional and requires `spatie/laravel-medialibrary`. Set `media_owner` to the model owning the media (e.g. `Post::class`) or a list of owner models; a media change then re-renders only that owner's URLs in entries tracking the owner model. Other pages showing that media, such as a gallery, return `new MediaChanges(Owner::class)` from `changeStrategies()`, optionally with `usesAny: fn (array $ownerKeys): bool`; they need a modification page. For other media sources call `SkyRaptor\LaravelSitemap\Facades\LaravelSitemap::ownerMediaChanged(Post::class, $keys)` after the media change. `ownerMediaChanged()` also re-renders records using that media.
- When records show files of a shared library model (e.g. a post's thumbnail and embedded images), set `media_owner` to the library model and implement `SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia` on the record model: `sitemapMediaUsage()` returns `[LibraryModel::class => [$this->thumbnail_id, ...]]`. Saves keep the `sitemap_media_usages` index in sync; it participates in active transactions, but plain Eloquent saves are not transactional by default. Use `DB::transaction()` when the record and index must be atomic; `TracksSitemapChanges` also wraps model `save()` and `delete()` operations. Run `php artisan sitemap:index-media` once after adopting the contract on existing data or after writes without Eloquent events. For pivot-only changes (`attach`, `detach`, `sync`), call `LaravelSitemap::mediaUsageChanged($record)` after updating the pivot; it refreshes the index and records the model change. A `touch()` is not sufficient for relation-based usage.
- With Filament Media Library's `MediaLibraryItemDriver`, set `media_owner` to `RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryItem::class` and return `[MediaLibraryItem::class => [$this->thumbnail_id, ...SkyRaptor\LaravelSitemap\Integrations\FilamentMediaLibrary\RichContentMedia::itemKeys($this->content)]]` for `MediaPicker` columns and `RichEditor` content.

### 3. Configure the cache and generation

- Set `laravel-sitemap.cache_store` to a cache store shared by all web, worker and scheduler processes that supports atomic locks. The default is `redis`; apps without Redis must change it (the `database` store also works, including on Vapor).
- All processes must also share a lock-capable default cache store and the default database connection. Read page revisions and entry queries from the primary database, not a lagging replica.
- `generation` defaults to `auto`: builds run on a queue worker, or in the next sitemap request when the default queue connection is `sync`. Force `queue` or `request` when needed; request mode needs no worker but each full rebuild must fit in a web request.
- In queue mode, keep queue workers and the scheduler running. Saves share one queued build delayed by `debounce` seconds (default 10, `0` disables).
- After deployment run `sitemap:generate --deployment`. It re-renders fixed entries and skips entries listing models unless their fingerprint (entry and model source, routes, `app.url`, Composer packages, and strategy state) changed. Implement `FingerprintedSitemapEntry::sitemapFingerprint()` when URLs depend on other values, such as configuration. Set the `release` config, e.g. to `env('SITEMAP_RELEASE')` holding the commit hash, to skip detection for an already synchronized release. Enable `deployment_baseline` to fall back to the deployment date for fixed URLs without a recorded modification. Schedule `sitemap:recover` every minute; also run it after restoring a database backup.
- Sitemap XML is stored on the filesystem disk named by `disk` (default `local`); the database lists only file names and hashes. Use a shared disk such as `s3` with several servers or on Cloud and Vapor, and back it up together with the database. A file a restored database names but the disk lost triggers one full rebuild that stores it again.
- Each web server keeps a local copy of the active sitemap, filled from the disk on first use (`local_copy_path`, default `storage/framework/sitemap`). Keep `local_copy_path` `null` on Vapor so it resolves to temporary storage.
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
