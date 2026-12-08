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

Incremental sitemap generation with durable change tracking, on a queue worker or on request, built on Spatie Laravel Sitemap.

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
            $model->published || ($event === 'updated' && $model->wasChanged('published'))
        );
    }
}
```

List entry classes in `config/laravel-sitemap.php`:

```php
'entries' => [BlogEntry::class],
'generation' => 'auto',
'cache_store' => 'redis',
'stylesheet_url' => 'https://example.test/sitemap.xsl',
'max_tags_per_sitemap' => 50000,
'max_bytes_per_sitemap' => 50000000,
```

Each tracked Eloquent model must use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges`. The concern listens for `created`, `updated`, and `deleted` inside database transactions and wraps individual saves and deletes in a transaction automatically. This lets the page timestamp and rebuild request commit with the change. An unchanged save does not request a rebuild. Override `shouldTrackModelChange()` on the entry to filter the model and event. For a model without a custom query, cold-start timestamps use its latest `updated_at` automatically.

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

The optional `stylesheet_url` is applied to sitemap XML and sitemap indexes. `max_tags_per_sitemap` defaults to 50,000 and accepts values from 1 through 50,000. `max_bytes_per_sitemap` defaults to 50,000,000 bytes (50 MB) and accepts values from 1 through 50,000,000. Files are split when either limit is reached, keeping each child sitemap and the index within the protocol size limit. If one URL fragment or the index itself cannot fit, the build fails and the previous publication remains available. When a sitemap is split, `/sitemap.xml` serves an index and numbered children such as `/sitemap_0.xml`; otherwise it serves a regular URL set. Index `lastmod` values use the page modification timestamps for entries represented in each child sitemap. Timestamps from entries with no unique URLs are also included in child index dates because removals can shift chunk boundaries; individual URL `lastmod` values remain unchanged.

`modificationPage()` identifies which recorded changes should refresh an entry. It does not replace a dynamic URL's per-model `lastmod`. Fixed URLs use the recorded page modification time, or fall back to the latest tracked model update or deployment timestamp. Override `updatedOnDeployment(): bool` to return `true` if later deployments should also count as modifications. Built-in entries without a modification page use the deployment timestamp and must not track models or settings.

If neither built-in base class fits, implement `SkyRaptor\LaravelSitemap\Contracts\SitemapEntry` directly. Laravel resolves the configured class from its container. Implement `urls()` to yield Spatie `Url` tags, `getLastModificationDate()` for the entry's index timestamp, and `modificationPage()` for its stable revision key (or `null` for no page-specific invalidation). Both URL and date methods receive the same immutable deployment timestamp. For model, settings, or media tracking, implement `Contracts\TrackedSitemapEntry`; `Concerns\TracksSitemapEntryChanges` provides the same defaults and date handling as the built-in entries.

The package serves `/sitemap.xml` from the last successful build. Entry results and the published entry manifest are stored in the database, so a cold runtime cache can restore the previous XML without querying application models. Recorded page changes recompute only entries tied to that page. The first build and `sitemap:generate` recompute every configured entry. Run a full build after changing an entry's class, URL logic, or modification page. Persisted URL data requires database storage proportional to the sitemap output.

In queue mode, if neither the runtime cache nor a persisted snapshot exists yet, the package queues the initial build and returns HTTP 503 with `Retry-After`. In request mode, the first request builds the sitemap. Remove any competing route or legacy `public/sitemap.xml`.

### Generation modes

Recording a change is always cheap: it stores the page revision and a rebuild request in the same transaction as the change. The `generation` option decides where the rebuild runs:

| Mode | Rebuilds run | Use when |
| --- | --- | --- |
| `queue` | On a queue worker, dispatched after the change commits. Warm sitemap reads need no database connection. | Queue workers are available. |
| `request` | In the next sitemap request (or `sitemap:generate` / `sitemap:recover`). Saves never build. | There is no queue worker. |
| `auto` (default) | `request` if the default queue connection uses the `sync` driver, otherwise `queue`. | |

Both modes keep the same guarantees. Only stale entries are rendered, so most rebuilds are cheap; the first build and `sitemap:generate` render every entry. A build superseded by a newer recorded change does not publish; the latest change remains pending and the previous publication stays available. In request mode, a sitemap request that finds another build running, whose build fails, or cannot check the database for pending work serves the last published sitemap. A failed build or database check is reported to your exception handler and the change stays pending for the next attempt. Request-mode reads check for pending work with one database query, and a full rebuild must fit within your web request timeout.

### Deployment and recovery

After migrations and deployment, restart web and worker processes, then run:

```bash
php artisan sitemap:set-deployment-timestamp
php artisan sitemap:generate
```

In queue mode, `sitemap:generate` queues the build; in request mode it builds immediately. Schedule recovery in the host application:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('sitemap:recover')->everyMinute();
```

In queue mode, run the scheduler and asynchronous queue workers continuously. Recovery requeues missing or pending work, including a failed post-commit dispatch or exhausted retries. Monitor queue and scheduler errors. Workers must enforce the job's 90-second timeout, and the queue retry or visibility timeout must exceed it. In request mode, recovery builds pending changes directly, so crawlers rarely wait for a rebuild; it is optional but recommended.

All web, worker and scheduler processes must share the configured sitemap cache store, a shared default cache store supporting atomic locks, and the default database connection. The sitemap store must also support atomic locks. The default sitemap store is Redis. The whole sitemap is cached as one value, so the store must accept values as large as your sitemap XML. If the cache rejects the value, cold reads still serve the stored sitemap from the database, but every cold read pays for assembling it. Page revisions and dynamic entry queries read from the primary database, not a lagging replica, so fresh revisions cannot be paired with stale URL data.

### Hosting on Laravel Cloud and Laravel Vapor

**Laravel Cloud:** use queue mode with a managed queue or a queue worker, and enable the scheduler. Keep worker clusters that process sitemap jobs awake rather than sleeping with the app cluster. Flex managed queues expect jobs to finish within 90 seconds, which matches the job timeout; use the Pro class for sitemaps that take longer to build. Point `cache_store` at a Laravel KV (Redis-compatible) store or the `database` cache store.

**Laravel Vapor:** Vapor's default DynamoDB cache limits items to 400 KB, which a sitemap with a few thousand URLs exceeds. Set `cache_store` to an attached Redis cache or the `database` cache store (create Laravel's `cache` and `cache_locks` tables). Use queue mode with SQS and set `queue-timeout` in `vapor.yml` above 90 seconds. API Gateway limits HTTP requests to 30 seconds, so request mode suits only sitemaps that rebuild well within that. Vapor runs the scheduler for you.

### Settings integration

Install `spatie/laravel-settings` version 3.10.2 or newer in the 3.x series. Set `settings_integration` to `true` in the package configuration, then declare settings on the entry:

```php
/** @return list<class-string<SiteSettings>> */
public function trackedSettings(): array
{
    return [SiteSettings::class];
}
```

Each tracked settings class must implement `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings`. The concern saves the settings and records the affected pages in one transaction. Spatie's database repository must use Laravel's default database connection, including when it uses a custom settings property model.

When settings caching is enabled, tracked settings are checked against committed page revisions. Saving tracked settings invalidates the cached values without writing to the cache; the next read fills it. Untracked settings keep Spatie's normal cache behavior.

### Other changes and page caches

Wrap other writes that emit model events, such as instance `increment()` or `decrement()`, in a transaction to track them. For direct SQL, bulk Eloquent updates or deletes, and muted model events, call `SkyRaptor\LaravelSitemap\Services\SitemapChanges::record(['blog'])` inside the same database transaction as the change.

An empty list records nothing. To explicitly rebuild every entry, use `SitemapChanges::requestFullRebuild()` or run `php artisan sitemap:generate`.

For application page data cached with tags, `SkyRaptor\LaravelSitemap\Support\PageCache::remember($page, $key, $tags, $callback)` isolates values by page, key, and database revision. A delayed write to an old revision cannot become current. It uses a one-day TTL and the default cache store, which must support tags. It bypasses the cache within database transactions.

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
