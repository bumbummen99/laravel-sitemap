<div align="center">
    <h1>Laravel Sitemap</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/v/skyraptor/laravel-sitemap.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/php-v/skyraptor/laravel-sitemap.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://badge.laravel.cloud/badge/skyraptor/laravel-sitemap?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/skyraptor/laravel-sitemap/actions"><img alt="GitHub Workflow Status (master)" src="https://img.shields.io/github/actions/workflow/status/skyraptor/laravel-sitemap/tests.yml?branch=master&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/dt/skyraptor/laravel-sitemap.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Queued sitemap generation with durable change tracking, built on Spatie Laravel Sitemap.

## Installation

You can install the package via Composer:

```bash
composer require skyraptor/laravel-sitemap
```

You may publish all of the package's resources at once:

```bash
php artisan vendor:publish --tag="laravel-sitemap"
```

Or, you may publish each resource individually:

### Publishing the Configuration File

```bash
php artisan vendor:publish --tag="laravel-sitemap-config"
```

### Publishing and Running the Migrations

```bash
php artisan vendor:publish --tag="laravel-sitemap-migrations"
php artisan migrate
```

For an existing application already using the `sitemap_page_modifications` and `sitemap_rebuilds` tables, retain its existing migrations rather than creating those tables twice. Publish and run the new additive migration as well; it adds `full_version` and the durable entry-result and snapshot tables.

## Usage

Define an entry for each sitemap URL:

```php
use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class BlogEntry extends SitemapEntry
{
    public function modificationPage(): ?string
    {
        return 'blog';
    }

    /** @return list<class-string<Post>> */
    public function trackedModels(): array
    {
        return [Post::class];
    }

    public function getUrl(): string
    {
        return route('blog');
    }

    /** @return list<Builder<Post>> */
    protected function trackedModelQueries(): array
    {
        return [Post::query()->where('published', true)];
    }

    public function shouldTrackModelChange(Model $model, string $event): bool
    {
        return $model instanceof Post && (
            $model->wasChanged('published')
            || ($model->published && ($event === 'deleted' || $model->wasRecentlyCreated || $model->wasChanged()))
        );
    }
}
```

List entry classes in `config/laravel-sitemap.php`:

```php
'entries' => [BlogEntry::class],
'cache_store' => 'redis',
'stylesheet_url' => 'https://example.test/sitemap.xsl',
'max_tags_per_sitemap' => 50000,
```

Each tracked Eloquent model must use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges`. The package registers observers for configured models. The trait wraps individual saves and deletes in a transaction so the page timestamp and rebuild request commit with the change. Use `shouldTrackModelChange()` when only some changes affect a page; it receives `saved` or `deleted`. For a model without a custom query, cold-start timestamps use its latest `updated_at` automatically.

For individual URLs per model, use `EloquentSitemapEntry` and return a filtered Eloquent query. The query is iterated in chunks of 1,000 records, and each URL uses that model's `updated_at` as `lastmod` (or the deployment timestamp if it is missing). If the model implements Spatie's `Sitemapable`, its `toSitemapTag()` is used automatically, including any extra tags on its `Url`:

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

class Post extends Model implements Sitemapable
{
    use TracksSitemapChanges;

    public function toSitemapTag(): Url|string|array
    {
        return Url::create(route('posts.show', $this))
            ->addImage(asset('images/'.$this->image_path));
    }
}

class PublishedPostsEntry extends EloquentSitemapEntry
{
    public function modificationPage(): ?string
    {
        return 'blog';
    }

    /** @return list<class-string<Post>> */
    public function trackedModels(): array
    {
        return [Post::class];
    }

    /** @return Builder<Post> */
    protected function query(): Builder
    {
        return Post::query()->where('published', true);
    }
}
```

`Sitemapable::toSitemapTag()` may return a URL string, a Spatie `Url`, or an array of either. Use the `Url` methods to add image, video, news, or alternate-language tags. Models that do not implement `Sitemapable` can instead be mapped by overriding `getUrlForModel(Model $model)` on the entry. Both built-in entry classes let you override `customizeUrl(Url $url, ?Model $model)` to add tags; `$model` is `null` for fixed URLs.

The optional `stylesheet_url` is applied to sitemap XML and sitemap indexes. `max_tags_per_sitemap` defaults to 50,000 and accepts values from 1 through 50,000. When a sitemap exceeds that limit, `/sitemap.xml` serves an index and numbered children such as `/sitemap_0.xml`; otherwise it serves a regular URL set. Index `lastmod` values use the page modification timestamps for entries represented in each child sitemap. Timestamps from entries with no unique URLs are also included in child index dates because removals can shift chunk boundaries; individual URL `lastmod` values remain unchanged.

`modificationPage()` identifies which recorded changes should refresh an entry. It does not replace a dynamic URL's per-model `lastmod`. Fixed URLs use the recorded page modification time, or fall back to the latest tracked model update or deployment timestamp. Override `updatedOnDeployment(): bool` to return `true` if later deployments should also count as modifications. Built-in entries without a modification page use the deployment timestamp and must not track models or settings.

If neither built-in base class fits, implement `SkyRaptor\LaravelSitemap\Contracts\SitemapEntry` directly. Laravel resolves the configured class from its container. Implement `urls()` to yield Spatie `Url` tags, `getLastModificationDate()` for the entry's index timestamp, and `modificationPage()` for its stable revision key (or `null` for no page-specific invalidation). Both URL and date methods receive the same immutable deployment timestamp. For model, settings, or media tracking, implement `Contracts\TrackedSitemapEntry`; `Concerns\TracksSitemapEntryChanges` provides the same defaults and date handling as the built-in entries.

The package serves `/sitemap.xml` from the last successful build. Entry results and the published entry manifest are stored in the database, so a cold runtime cache can restore the previous XML without querying application models. Recorded page changes recompute only entries tied to that page. The first build and `sitemap:generate` recompute every configured entry. Run a full build after changing an entry's class, URL logic, or modification page. Persisted URL data requires database storage proportional to the sitemap output.

If neither the runtime cache nor a persisted snapshot exists yet, the package queues the initial build and returns HTTP 503 with `Retry-After`. Remove any competing route or legacy `public/sitemap.xml`.

### Deployment and recovery

After migrations and deployment, restart web and worker processes, then run:

```bash
php artisan sitemap:set-deployment-timestamp
php artisan sitemap:generate
```

Generation is queued, not synchronous. Schedule recovery in the host application:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('sitemap:recover')->everyMinute();
```

Run the scheduler and asynchronous queue workers continuously. Recovery requeues missing or pending work, including a failed post-commit dispatch or exhausted retries. Monitor queue and scheduler errors. Workers must enforce the job's 90-second timeout, and the queue retry or visibility timeout must exceed it.

All web, worker and scheduler processes must share the configured sitemap cache store, a shared default cache store supporting atomic locks, and the default database connection. The sitemap store must also support atomic locks. The default sitemap store is Redis. Page revisions and dynamic entry queries read from the primary database, not a lagging replica, so fresh revisions cannot be paired with stale URL data.

### Settings integration

Install `spatie/laravel-settings` version 3.10.2 or newer in the 3.x series. Set `settings_integration` to `true` in the package configuration, then declare settings on the entry:

```php
/** @return list<class-string<SiteSettings>> */
public function trackedSettings(): array
{
    return [SiteSettings::class];
}
```

Each tracked settings class must implement `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings`. Tracked settings must use Spatie's database repository on Laravel's default database connection.

The optional integration replaces Spatie's settings cache factory and event subscriber so cached tracked settings are checked against committed page revisions. Untracked settings keep the normal cache behavior. If settings caching is enabled, deploy this integration to all web, worker and scheduler processes together: old processes cannot understand the revisioned cache format. Existing unversioned cached tracked settings are ignored.

### Other changes and page caches

For changes that cannot be observed through individual model saves or settings saves, call `SkyRaptor\LaravelSitemap\Services\SitemapChanges::record(['blog'])` inside the same database transaction as the change. Direct SQL, bulk Eloquent updates or deletes, and muted model events are not automatically tracked.

An empty list records nothing. To explicitly rebuild every entry, use `SitemapChanges::requestFullRebuild()` or run `php artisan sitemap:generate`.

For application page data cached with tags, `SkyRaptor\LaravelSitemap\Support\PageCache::remember($page, $key, $tags, $callback)` uses a per-page database revision and a one-day TTL. This prevents a delayed stale cache write from becoming the current page cache. It uses the default cache store, which must support tags. It bypasses the cache within database transactions.

Media mapping is application-specific: override `usesMedia(int|string $id)` on entries with a modification page and call `SkyRaptor\LaravelSitemap\Facades\LaravelSitemap::mediaChanged($id)` from the application's media event listeners. This is best-effort: file storage and the database cannot commit atomically, so a crash between a file write and its event can be missed. Recovery cannot detect changes that were never recorded.

On cold start, model timestamps cannot reconstruct earlier deletions or unpublishing. For manual database integrations, ensure the underlying data and sitemap records use the same default database connection.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing to Laravel Sitemap! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [Patrick Henninger](https://github.com/skyraptor)
- [All Contributors](../../contributors)

## License

Laravel Sitemap is licensed under [AGPL-3.0-only](LICENSE.md) with a
[Library Integration Exception](COPYING.EXCEPTION). The exception permits
independently written applications to use the package under their own license,
including proprietary terms; the package and its covered modifications remain
subject to the AGPL.

Skills retain their existing MIT license notices.
