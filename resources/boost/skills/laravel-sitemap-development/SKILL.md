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

- Publish `laravel-sitemap-config` and `laravel-sitemap-migrations`; run migrations.
- Register explicit `SkyRaptor\LaravelSitemap\Entries\SitemapEntry` classes in `laravel-sitemap.entries`. Define `getUrl()`, `MODIFICATION_PAGE`, and tracked models; add `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges` to those models.
- Override `trackedModelQueries()` only for constrained cold-start queries and `shouldTrackModelChange()` for conditional model events.
- For Spatie Settings, explicitly enable `settings_integration`, declare tracked settings, and use `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings`.
- For application-specific media events, override `usesMedia()` and call `app(SkyRaptor\LaravelSitemap\Services\LaravelSitemap::class)->mediaChanged($id)` after the media change.

### 3. Operate the queue

- After deployment run `sitemap:set-deployment-timestamp` and `sitemap:generate`.
- Schedule `sitemap:recover` every minute and keep queue workers and the scheduler running.
- Share the configured lock-capable cache, default lock-capable cache, and default database among processes. Read revisions from the primary database.
- `/sitemap.xml` returns the last generated XML or HTTP 503 and queues generation when missing.

## Rules, References, and Templates

Read before executing:

- See the package README for configuration, existing-table adoption, cache and operational limitations.

## Examples

- Call `SkyRaptor\LaravelSitemap\Services\SitemapChanges::record(['blog'])` inside a database transaction for a bulk change that bypasses model events.

## Anti-patterns

- do not document package internals here; keep the skill focused on adoption in Laravel apps
- do not assume storage writes and media events are atomic or that bulk and muted events are tracked automatically
