<div align="center">
    <h1>Laravel Sitemap</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/v/skyraptor/laravel-sitemap.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/php-v/skyraptor/laravel-sitemap.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://badge.laravel.cloud/badge/skyraptor/laravel-sitemap?style=flat" alt="Laravel versions"></a>
    <a href="https://github.com/bumbummen99/laravel-sitemap/actions"><img alt="GitHub Workflow Status (master)" src="https://img.shields.io/github/actions/workflow/status/bumbummen99/laravel-sitemap/tests.yml?branch=master&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/skyraptor/laravel-sitemap"><img src="https://img.shields.io/packagist/dt/skyraptor/laravel-sitemap.svg?style=flat-square" alt="Total Downloads"></a>
</p>

Incremental sitemap generation with durable change tracking, on a queue worker or on request, built on Spatie Laravel Sitemap.

## Installation

Install via Composer. PHP's zlib extension is optional; when installed, it reduces stored sitemap entry data:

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

### Running the Migrations

```bash
php artisan migrate
```

Before upgrading an app that previously published the sitemap migrations under different filenames, set `load_migrations` to `false` and keep those copies. In that mode, copy only new migration files into your app: republishing the whole directory can give an already-applied migration a second filename. With automatic loading, run `migrate` before restarting web and worker processes; there is nothing to publish.

## Usage

Define an entry for each sitemap URL:

```php
use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class BlogEntry extends SitemapEntry
{
    public function modificationPage(): ?string
    {
        return 'blog';
    }

    public function changeStrategies(): array
    {
        return [
            new EloquentModelChanges([Post::class], when: fn (Post $post, string $event): bool => $post->published
                || ($event === 'updated' && $post->wasChanged('published'))),
        ];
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
}
```

List entry classes in `config/laravel-sitemap.php`:

```php
'entries' => [BlogEntry::class],
'generation' => 'auto',
'cache_store' => 'redis',
'disk' => 'local',
'local_copy_path' => null,
'stylesheet_url' => 'https://example.test/sitemap.xsl',
'max_tags_per_sitemap' => 50000,
'max_bytes_per_sitemap' => 50000000,
'http_cache' => ['max_age' => 60, 'stale_while_revalidate' => 60, 'stale_if_error' => 86400],
```

An entry declares what its URLs depend on in `changeStrategies()`; see [Change strategies](#change-strategies). Tracked Eloquent models need no trait. The package listens for `created`, `updated`, and `deleted`; an unchanged save does not request a rebuild. The optional `when` closure of `EloquentModelChanges` filters model events. On a cold start, a tracked model without a custom query contributes its latest `updated_at`.

To share dependencies such as a footer across fixed URLs, set `shared.models` and `shared.settings` to lists of class names. They are added to each `SitemapEntry` that has a modification page, alongside its own dependencies. They do not invalidate per-model URL lists.

To make the content write and sitemap record atomic, wrap writes in a transaction on the default database connection. The optional `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges` trait wraps individual saves and deletes for you. Without either, the model write is already committed when the package records the event.

For individual URLs per model, use `EloquentSitemapEntry` and return a filtered Eloquent query. A full render iterates the query in chunks of 1,000 records. When tracked models change, a build re-renders only the changed models' URLs, querying them by key, so editing one post never re-queries the others; a model that the query no longer returns, because it was deleted or unpublished, loses its URLs. Each URL uses that model's `updated_at` as `lastmod`; URLs whose model has no `updated_at` omit `lastmod`. Override `lastModificationDateFor(Model $model): ?CarbonInterface` to use another column or a baseline date. If the model implements Spatie's `Sitemapable`, its `toSitemapTag()` is used automatically, including any extra tags on its `Url`:

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

class Post extends Model implements Sitemapable
{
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

    public function changeStrategies(): array
    {
        return [new EloquentModelChanges([Post::class])];
    }

    /** @return Builder<Post> */
    protected function query(): Builder
    {
        return Post::query()->where('published', true);
    }
}
```

`Sitemapable::toSitemapTag()` may return a URL string, a Spatie `Url`, or an array of either. Use the `Url` methods to add image, video, news, or alternate-language tags. Models that do not implement `Sitemapable` can instead be mapped by overriding `getUrlForModel(Model $model)` on the entry. Both built-in entry classes let you override `customizeUrl(Url $url, ?Model $model)` to add tags; `$model` is `null` for fixed URLs.

The optional `stylesheet_url` is applied to sitemap XML and sitemap indexes. `max_tags_per_sitemap` defaults to 50,000 and accepts values from 1 through 50,000. `max_bytes_per_sitemap` defaults to 50,000,000 bytes (50 MB) and accepts values from 1 through 50,000,000. Files are split when either limit is reached, keeping each child sitemap and the index within the protocol size limit. If one URL fragment or the index itself cannot fit, the build fails and the previous publication remains available. When a sitemap is split, `/sitemap.xml` serves an index and numbered children such as `/sitemap_0.xml`; otherwise it serves a regular URL set. URLs keep their child sitemap across builds: new URLs fill free space, and a removed URL leaves its child shorter rather than shifting every later URL. A build re-assembles only the children whose URLs changed, and each index `lastmod` is the time that child's content last changed, so crawlers re-fetch only changed children. Individual URL `lastmod` values remain unchanged. A URL listed by several entries appears once; when the listed copy disappears, a remaining duplicate takes its place. Changing `max_tags_per_sitemap` or `max_bytes_per_sitemap` re-places every URL in the next build.

By default the package keeps one file and splits it only by size. To split URLs by your own rule, for example one child sitemap per day of posts, put them in named groups. Set the `$sitemapGroup` property for all URLs of an entry, or override `sitemapGroupFor(Model $model)` on an `EloquentSitemapEntry` to group each model:

```php
use Illuminate\Database\Eloquent\Model;

class PublishedPostsEntry extends EloquentSitemapEntry
{
    // ...

    protected function sitemapGroupFor(Model $model): ?string
    {
        return 'posts-'.$model->published_at->format('Y-m-d');
    }
}
```

Each group is served as `/sitemap-{group}.xml`, e.g. `/sitemap-posts-2026-01-01.xml`. A group exceeding the size limits continues in `/sitemap-{group}_1.xml` and so on. Ungrouped URLs keep the numbered `/sitemap_N.xml` children. As soon as any URL has a group, `/sitemap.xml` serves an index listing the ungrouped children first, then the groups in alphabetical order. A group name is a lowercase slug of up to 64 letters, digits and dashes; any other name fails the build. Derive groups from values that rarely change, such as the publication date rather than `updated_at`: moving a URL to another group re-assembles both groups. Custom entries implement the `SkyRaptor\LaravelSitemap\Contracts\GroupedSitemapEntry` contract and return the group of each `Url` from `sitemapGroup(Url $url)`. Return `null` for an ungrouped URL.

`modificationPage()` identifies which recorded changes should refresh an entry. It does not replace a dynamic URL's per-model `lastmod`. Fixed URLs use the recorded page modification time, or fall back to the latest tracked model update. Set `deployment_baseline` to `true` to also consider the date of the last `php artisan sitemap:generate --deployment` for fixed URLs without a recorded change. A later deployment does not overwrite recorded page dates or dates on per-model URLs. When no date is known, `lastmod` is omitted. Entries without a modification page may only use deployment strategies.

### Change strategies

`changeStrategies()` lists everything an entry depends on; the built-in entries return none by default:

```php
use App\Models\Category;
use App\Models\Post;
use Carbon\CarbonImmutable;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\ChangeStrategies\FileContentHash;
use SkyRaptor\LaravelSitemap\ChangeStrategies\FileModificationTime;
use SkyRaptor\LaravelSitemap\ChangeStrategies\MediaChanges;
use SkyRaptor\LaravelSitemap\ChangeStrategies\SettingsChanges;
use SkyRaptor\LaravelSitemap\ChangeStrategies\StaticTimestamp;

public function changeStrategies(): array
{
    return [
        new StaticTimestamp(CarbonImmutable::parse('2026-01-15 UTC')),
        new FileModificationTime([resource_path('content/about.md')]),
        new FileContentHash([resource_path('content/about.md'), resource_path('content/team.md')]),
        new EloquentModelChanges([Post::class]),
        new EloquentModelChanges([Category::class], wholeEntry: true),
        new SettingsChanges([SiteSettings::class]),
        new MediaChanges(MediaLibraryItem::class),
    ];
}
```

Choose a strategy by where a change comes from, so detection costs something only when something changes:

- Data your app writes, such as blog posts, changes at runtime: use `EloquentModelChanges`. Each write records only its own change, and a deployment never queries the data. Record writes that bypass model events with `LaravelSitemap::modelsChanged()`.
- Settings saved at runtime: use `SettingsChanges`; see [Settings integration](#settings-integration).
- Media of another model shown on a page, such as a gallery: use `MediaChanges`; see [Other changes](#other-changes).
- Content shipped with your code, such as views or Markdown files, changes only when you deploy: use `StaticTimestamp`, `FileModificationTime`, or `FileContentHash`. `sitemap:generate --deployment` checks them; a changed dependency re-renders the whole entry.

Each file is read at most once per deployment however many entries depend on it, and all stored file states are loaded with one query. `FileContentHash` stores each file's hash in `sitemap_artifact_states`; its `lastmod` is the time a file's content was first observed and each time it later changes. Files are identified by their path within the application, so deploying unchanged files to a new release directory keeps their dates. Set `release` in the published config, for example to `env('SITEMAP_RELEASE')` holding the deployed commit hash, to skip change detection when a deployment runs again for a release it already synchronized. Run migrations after upgrading, including the new migration if migrations were previously published manually.

`EloquentModelChanges` reacts to the listed model events immediately. By default, it invalidates only URLs for the changed model keys (including an old key when a primary key changes); set `wholeEntry: true` when the event affects every URL in the entry. Pass `when: fn (Model $model, string $event): bool` to ignore some model events; changes recorded with `LaravelSitemap::modelsChanged()` always apply. Model, settings and media strategies require an entry `modificationPage()`. Each entry may list a strategy with the same key only once.

Deployment strategy dates apply to every URL of the entry when rendering: a URL without `lastmod`, or with an older one, gets the latest known deployment date. Custom `DeploymentStrategy` implementations must return stable fingerprints and identifiers, use inexpensive checks, and keep their dependency state unchanged while a build is running. Use `EventDrivenStrategy` to define other Eloquent event scopes; its `affectedKeys()` returns the model keys or `null` to invalidate the whole entry.

If neither built-in base class fits, implement `SkyRaptor\LaravelSitemap\Contracts\SitemapEntry` directly. Laravel resolves the configured class from its container. Implement `urls()` to yield Spatie `Url` tags (a changed page re-renders all of them; implement `Contracts\KeyedSitemapEntry` to re-render only changed models and to split a full render across workers, as `EloquentSitemapEntry` does, whose `urls()` is therefore final: `urlsByItem()` yields each model's URLs by key, for the given keys or for the ascending key range after `$afterKey` up to `$untilKey`, and `itemKeyAfter()` returns the key at a position after a key, reading only keys), `getLastModificationDate()` for the entry's index timestamp (or `null` if unknown), and `modificationPage()` for its stable revision key (or `null` for no page-specific invalidation). To declare change strategies, implement `Contracts\HasChangeStrategies`; `Concerns\TracksSitemapEntryChanges` provides the same defaults and date handling as the built-in entries.

The package serves `/sitemap.xml` from the last successful build. Each rendered URL is stored as an XML fragment in the `sitemap_urls` table, so a build re-assembles only the child sitemaps whose URLs changed. The XML files are stored once per content hash on the filesystem disk named by `disk` (`local` by default), under `sitemap/{hash}.xml`. The database lists only their names, hashes and sizes in `sitemap_published_files`, so a publication still switches atomically in one transaction. Servers therefore read the published XML at any point of a running build, without querying application models or re-assembling XML. Files are deleted from the disk as soon as the transaction that stops referencing them commits; a rolled back build deletes nothing. Recorded page changes re-render only entries tied to that page, or only the changed models of an `EloquentSitemapEntry`. The first build and `sitemap:generate` render every configured entry; if that produces identical files and the configured entries and limits are unchanged, nothing is republished. `sitemap:generate --deployment` renders only what a deployment may have changed; see [Deployment and recovery](#deployment-and-recovery). Run a full build after changing an entry's modification page or URL logic outside its fingerprint. Persisted URL data requires database storage of about one to two times the sitemap output, and the disk holds about one copy of it.

In queue mode, if no persisted snapshot exists yet, the package queues the initial build and returns HTTP 503 with `Retry-After`. In request mode, the first request builds the sitemap. Remove any competing route or legacy `public/sitemap.xml`.

### Serving path

After the database commits, each build switches a small pointer in the sitemap cache to its publication. The cache holds no XML. Every web server or container keeps a local copy of the active sitemap, in `storage/framework/sitemap` by default:

1. A warm request reads only the small pointer from the cache and streams the requested file from local disk. It runs no database query.
2. When the pointer names a publication this server has not seen yet, or the cache is cold, it reads the file list from the database and only the requested file from the disk, verified against its content hash, and installs it locally. Other children are installed when requested. A new sitemap therefore reaches every server on its next request; no file needs to be cleared.
3. A cold read also repairs the cache pointer. It never replaces a newer publication.

The cache holds no state that the database cannot rebuild, so it may be flushed, run without persistence or swapped for another endpoint. `sitemap:recover` repoints the cache if it names another publication than the database. Run it after restoring a database backup, before reopening traffic, to replace a pointer left over from after the backup.

Back up and restore the disk together with the database. If a restored database names a file the disk no longer holds, for example because a later build already replaced and deleted it, the first request for it reports the missing file, requests one full rebuild and answers `503` with `Retry-After` until that rebuild has stored every missing file again. In request mode the same request rebuilds and serves the sitemap. Unchanged child sitemaps are assembled again from the stored URLs, so the rebuild re-renders entries but publishes the same content.

Local copies are written to a temporary directory and moved into place atomically, so concurrent requests and processes never see partial files. Each server keeps the two newest publications and deletes older ones. Retained local copies use up to about twice the sitemap's size, excluding in-flight temporary files. If the directory is not writable, the failure is reported and every request reads the file from the disk instead. Set `local_copy_path` to use another directory. Leave it `null` on Laravel Vapor, so that the copy is written to Vapor's writable `/tmp` storage at runtime.

### HTTP caching

Sitemap responses are built for crawlers and CDNs. Every published file is sent with `Cache-Control: public` and a content-based `ETag`. A request whose `If-None-Match` matches the current file, including a weak `W/` validator from a compressing proxy, gets an empty `304 Not Modified`. Each child sitemap has its own validator, so crawlers refetch only files that changed. Responses set no cookies, so shared caches can store them.

Tune the lifetimes, in seconds, with `http_cache`. By default, `max_age` is 60, `stale_while_revalidate` is 60, and `stale_if_error` is 86,400. Each value must be a non-negative integer. While your application responds normally, a new publication reaches clients within `max_age` plus `stale_while_revalidate` (two minutes by default). A CDN then revalidates about once a minute; in queue mode that is one small cache read, a local file read, and usually an empty `304`, with no database query. If revalidation fails because your application errors or is down, `stale_if_error` lets caches keep serving the old sitemap for up to `max_age` plus `stale_if_error` (about 24 hours by default). To limit how long clients can see an old sitemap, lower all three values. The 503 response before the first build and 404 responses for missing child sitemaps send `Cache-Control: no-store`, so caches never keep them after a sitemap is published.

In queue mode, every committed change also notes a marker in the sitemap cache store, and each publication records the last marker it reflects. While a noted change is not published yet, responses send `Cache-Control: public, no-cache` with the same `ETag` and `stale-if-error`, so clients and CDNs revalidate on every request (usually an empty `304`) and see the update as soon as it is published; afterwards the normal lifetimes apply again. Reading the markers is part of the same cache read that finds the active publication. If the markers are evicted, responses revalidate until the next publication. In request mode, a response served while another process builds, or after a capped build left changes pending, sends the same `no-cache` header.

Put a CDN or reverse proxy in front of the sitemap routes when many bots crawl them. It answers repeat requests from its own cache and revalidates with your application only after `max_age` expires.

### Generation modes

Recording a change stores the page revision and a rebuild request, joining the caller's database transaction when one is open. The `generation` option decides where the rebuild runs:

| Mode | Rebuilds run | Use when |
| --- | --- | --- |
| `queue` | On a queue worker, `debounce` seconds (default 10) after the change commits. Warm sitemap reads need no database connection. | Queue workers are available. |
| `request` | In the next sitemap request (or `sitemap:generate` / `sitemap:recover`). Saves never build. | There is no queue worker. |
| `auto` (default) | `request` if the default queue connection uses the `sync` driver, otherwise `queue`. | |

In queue mode, saves only queue a build while none is waiting, so concurrent writers share one queued job rather than piling up jobs. The job is delayed by `debounce` seconds so a burst of saves is published by one build; changes saved while a build runs queue the next one. The delay is not reset by later saves, so constant writes cannot postpone publication: a change normally reaches the sitemap within `debounce` seconds plus one build. Set `debounce` to `0` to build as soon as a worker is free. Your queue driver must support delays of that length (SQS allows up to 900 seconds).

Both modes keep the same guarantees. Only stale entries or changed models are rendered and only changed child sitemaps re-assembled, so most rebuilds are cheap; the first build and `sitemap:generate` render every entry. A build cannot publish if another worker has already committed a build since it started. Changes recorded during a build do not discard it: it publishes what it rendered, and those changes stay pending for the next build, so frequent writes cannot starve publication. Generate outside any open application database transaction; use `SitemapChanges` to record rebuild requests inside the transaction. In request mode, a sitemap request that finds another build running serves the last published sitemap immediately instead of waiting for the lock; one whose build fails or cannot check the database serves it as well, if available. Failures are reported to your exception handler. Request-mode reads check pending work and the committed revision in one database query, so a failed cache publication is repaired on the next request without rerendering. A full rebuild must fit within your web request timeout.

Recording a change only inserts a row into the `sitemap_changes` log and never updates a shared counter row, so on MySQL and PostgreSQL concurrent transactions that change the same page do not lock each other's rows. The database's own write limits still apply: SQLite, for example, allows only one writer at a time. Each build claims up to 50,000 of the oldest committed changes in short primary-key range updates, together with every later committed change they supersede (repeated changes of the same model, or of a page whose claimed change already re-renders it whole, or everything after a full rebuild request, up to 250,000 rows per build), renders what they outdate, and folds them into the page versions when it publishes, so one build's queries, memory and duration stay bounded however many changes are waiting. A larger backlog is published by consecutive builds, oldest changes first; while changes are pending, sitemap responses tell clients not to cache them (see HTTP caching). A build whose claimed changes outdate no entry consumes them without republishing. Outdated entries are rendered in chunks of 1,000 models. The build job renders them itself and, while chunks are left, queues one render job for the entry; each render job leases the next chunk and queues one more while chunks are left, so every free worker on all your queue servers joins a large render, such as millions of posts in one `EloquentSitemapEntry`, while at most one job per entry waits in the queue. A chunk is staged in one transaction by the first worker that finishes it; a chunk whose worker failed is released at once, and one whose worker died is leased again after 120 seconds. The job staging the last chunk queues the build again, which publishes once every entry is staged. Render jobs that a newer publication overtook stage nothing. In queue mode a job runs such builds back to back until the backlog is consumed or half its timeout has passed, then queues a follow-up job; in request mode each generating request runs one build. A slow transaction that commits during a build stays pending for the next one. A failed build's retry consumes exactly the changes it claimed, so it reuses the URLs it already rendered and staged. Because superseded changes are consumed together, the log holds at most about one row per distinct changed model or page while builds keep up; only builds that stop entirely, or more distinct changes than workers can render, let it grow. Keep queue workers and recovery running.

### Deployment and recovery

After migrations and deployment, restart web and worker processes, then run:

```bash
php artisan sitemap:generate --deployment
```

A deployment re-renders every entry that does not list models, such as fixed pages, and records the deployment date for `deployment_baseline`. When `release` is set and was already synchronized, the deployment step does nothing. Entries listing models, such as an `EloquentSitemapEntry`, keep their URLs and are not queried unless their fingerprint changed since they were last rendered as a whole. The fingerprint covers the source of the entry and its tracked models, including parent classes and traits, the registered routes, `app.url` and the installed Composer package versions. Model data needs no check, because tracked changes already re-render the affected models. Implement `FingerprintedSitemapEntry` and return values such as configuration from `sitemapFingerprint()` when an entry's URLs depend on anything else. Writes that bypass model events and are not recorded with `SitemapChanges` or `LaravelSitemap::modelsChanged()` are not picked up by a deployment.

To re-render specific entries as a whole without changing any page date, e.g. after changing URL logic the fingerprint does not cover, run `php artisan sitemap:generate --entry="App\Sitemap\Entries\BlogPosts"`. The option can be repeated. Without options, `sitemap:generate` re-renders every entry.

In queue mode, `sitemap:generate` queues the build; in request mode it builds immediately. Schedule recovery in the host application:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('sitemap:recover')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping();
```

For applications whose scheduler runs on multiple servers, add `->onOneServer()->withoutOverlapping()` to scheduled recovery. `onOneServer()` requires all servers to share Laravel's default cache store, configured with a driver that supports atomic locks. The package does not register this schedule automatically; the application owns its schedule and may choose its frequency and locking policy.

In queue mode, run the scheduler and asynchronous queue workers continuously. Recovery requeues missing or pending work, including a failed post-commit dispatch or exhausted retries. A job that finds another build running exits without waiting or reporting an error; the active build queues a follow-up if changes remain. Requests for a missing or outdated sitemap queue a build only if no earlier request already did: the first one leaves a marker in the sitemap cache that stays until a build job finds nothing left to do, through retries, back-to-back builds and parallel entry renders. Any number of requests, before or during a build, therefore queue at most one build. If a worker dies with the marker in place, it expires after 300 seconds plus `debounce`, and recovery queues pending work in the meantime. If a build fails or a worker is killed, recovery queues the pending work again. Real build failures are retried up to 15 attempts. If a build commits but the cache rejects its publication, the job's retry republishes the committed snapshot without rerendering. Monitor queue and scheduler errors. Workers must enforce the job's 90-second timeout, and the queue retry or visibility timeout must exceed it. In request mode, recovery builds pending changes directly, so crawlers rarely wait for a rebuild; it is optional but recommended.

All web, worker and scheduler processes must share the configured sitemap cache store, a shared default cache store supporting atomic locks, the default database connection and the sitemap `disk`. The sitemap store must also support atomic locks. The default sitemap store is Redis; it holds only the publication pointer, change markers and locks, never XML. The default `local` disk suits a single server; with several servers or containers, use a shared disk such as `s3`. On a single server with the `local` disk the XML exists twice, on the disk and in the local copy. A process killed between a build's commit and its file deletion leaves unreferenced files on the disk; they are harmless and are not swept.

Rendered URLs are staged in `sitemap_staged_urls` until the build commits them; staging left by a killed build is removed by the next build. Generation, cold recovery and HTTP responses use disk-backed streams rather than accumulating the complete publication in PHP memory, including image, video, news and alternate-language metadata. Provide a writable PHP temporary directory with space for entry records, assembled XML and concurrent builds/restores, in addition to retained local copies. Completed temporary files are closed and reopened as needed rather than holding one descriptor per child. Temporary files are deleted when released; files left by killed processes or Lambda invocations (`sitemap-*` in the PHP temporary directory) are removed an hour later by the next process that creates one. URLs are de-duplicated in the database, so memory grows only with the file manifest and the largest individual URL fragment; custom entries must yield URLs rather than first collecting every tag in an array. Test your largest workload against production memory, disk and timeout limits. Response-buffering middleware can defeat HTTP streaming.

Page revisions and dynamic entry queries read from the primary database, not a lagging replica, so fresh revisions cannot be paired with stale URL data.

### Hosting on Laravel Forge, Laravel Cloud and Laravel Vapor

The default local copy suits all three platforms. On Forge it lives in the site's shared storage, so it survives deployments. Each Cloud instance and each Vapor container keeps its own copy, which it fills from the sitemap disk on first use. On Cloud and Vapor, set `disk` to an object storage disk such as `s3`, since instance storage is neither shared nor persistent.

**Laravel Forge:** use queue mode with a queue worker daemon and the scheduler. Point `cache_store` at the Redis server shared by all application servers.

**Laravel Cloud:** use queue mode with a managed queue or a queue worker, and enable the scheduler. Keep worker clusters that process sitemap jobs awake rather than sleeping with the app cluster. Flex managed queues expect jobs to finish within 90 seconds, which matches the job timeout; use the Pro class for sitemaps that take longer to build. Point `cache_store` at a Laravel KV (Redis-compatible) store or the `database` cache store.

**Laravel Vapor:** prefer an attached Redis cache or the `database` cache store (create Laravel's `cache` and `cache_locks` tables). The cache stores no XML, so DynamoDB's item limit does not apply, but validate its lock behavior before choosing it. Local copies and build/restore temporary files count against the function's `tmp-storage` (512 MB by default); increase it for media-heavy sitemaps. Use queue mode with SQS and set `queue-timeout` in `vapor.yml` above 90 seconds. API Gateway limits HTTP requests to 30 seconds, so request mode suits only sitemaps that rebuild well within that. Vapor runs the scheduler for you.

### Settings integration

Install `spatie/laravel-settings` version 3.10.2 or newer in the 3.x series. Set `settings_integration` to `true` in the package configuration, then declare settings on the entry:

```php
use SkyRaptor\LaravelSitemap\ChangeStrategies\SettingsChanges;

public function changeStrategies(): array
{
    return [new SettingsChanges([SiteSettings::class])];
}
```

Each tracked settings class must implement `SkyRaptor\LaravelSitemap\Contracts\TrackedSettings` and use `SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings`. The concern saves the settings and records the affected pages in one transaction. Spatie's database repository must use Laravel's default database connection, including when it uses a custom settings property model.

When settings caching is enabled, tracked settings are checked against committed page revisions. Saving tracked settings invalidates the cached values without writing to the cache; the next read fills it. If all settings caches are disabled, the package leaves Spatie's cache factory alone. Untracked settings keep Spatie's normal cache behavior.

### Other changes

For direct SQL, bulk Eloquent updates or deletes, and muted model events, call `SkyRaptor\LaravelSitemap\Facades\LaravelSitemap::modelsChanged()` inside the same database transaction as the write. It resolves the affected pages from the model class and does not apply the per-instance event filter. Pass the affected keys when known to re-render only those models' URLs:

```php
LaravelSitemap::modelsChanged(Post::class, $postIds);
```

Filament table reordering is a bulk update without model events. Add `SkyRaptor\LaravelSitemap\Concerns\TracksFilamentReordering` to the list page or relation manager with the reorderable table. It runs Filament's reordering and records the reordered models in one transaction. Override `recordSitemapReordering(array $order)` to record something narrower, for example a single page whose content depends on the order:

```php
use SkyRaptor\LaravelSitemap\Concerns\TracksFilamentReordering;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

class ListProjects extends ListRecords
{
    use TracksFilamentReordering;

    protected function recordSitemapReordering(array $order): void
    {
        SitemapChanges::record(['portfolio']);
    }
}
```

For page-specific changes unrelated to a model, use `SitemapChanges::record(['blog'])`. If using the optional transaction trait, wrap instance `increment()` or `decrement()` in a transaction as well; the trait does not wrap them.

Entries based on `EloquentSitemapEntry` re-render the listed keys of their own model. To map a change of a related model, such as a renamed category, override `outdatedItemKeys(string $model, array $keys)` to return the keys of the listed models it appears in, or `null` to re-render the whole entry.

An empty list records nothing. To explicitly rebuild every entry, use `SitemapChanges::requestFullRebuild()` or run `php artisan sitemap:generate`. To rebuild specific entries without changing page dates, use `SitemapChanges::requestEntryRebuild([BlogPosts::class])` or `sitemap:generate --entry`.

Media tracking is optional and requires `spatie/laravel-medialibrary` (`composer require spatie/laravel-medialibrary`). Set `media_owner` to the Eloquent class that owns the media files, e.g. `Post::class`, or to a list such as `[Post::class, Project::class]`. A media change then counts as an `updated` change of its owner: entries that track the owner model (`EloquentModelChanges` with the `updated` event) re-render only that owner's URLs, without querying or scanning other entries, so an `EloquentSitemapEntry` listing posts can include image tags at constant cost. Moving media to another model refreshes both owners. For pages that show another model's media, such as a gallery, add `new MediaChanges(Owner::class)` to the entry, which needs a modification page. It re-renders the whole entry when media of any owner of that class changes, also when the owner itself is edited or deleted; pass `usesAny: fn (array $ownerKeys): bool` to check whether the page shows any of the changed owners. Only entries with a `MediaChanges` strategy for the owner are checked. The package listens to Spatie's media model, file and conversion events and owner edits and deletions, and collects committed owner keys once per request, Artisan command or queue attempt using Laravel's deferred callbacks. Dependency declarations are indexed in memory per PHP process, and model events resolve only entries that track the changed model. For other media sources, call `LaravelSitemap::ownerMediaChanged(Post::class, $postKeys)`, which also re-renders records using that media, or with a single owner `LaravelSitemap::mediaChanged($ownerKey)`. File events are best-effort: recovery cannot detect changes that were never recorded.

When records show files owned by a shared library model, such as a post whose thumbnail and embedded images are library items, set `media_owner` to the library model and implement `SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia` on the record model. `sitemapMediaUsage()` returns the owner keys the record shows per owner class (`null` keys are ignored). The package synchronously keeps a `sitemap_media_usages` index in sync when such a record is created, changed, restored or deleted, so a changed, replaced, renamed or deleted library item re-renders only the records that show it, with one indexed lookup per batch of changed items. Index writes participate in an active database transaction, but plain Eloquent saves are not transactional by default; wrap writes in `DB::transaction()` when the record and index must be atomic. `TracksSitemapChanges` also wraps model `save()` and `delete()` operations in transactions. After adopting the contract on existing data, or after writing records without Eloquent events, index them once:

```bash
php artisan sitemap:index-media            # models tracked by the configured entries
php artisan sitemap:index-media "App\Models\Post"
```

The index sees only what `sitemapMediaUsage()` reads from the record's own attributes. Changes made only through a pivot table (`attach`, `detach`, `sync`) fire no model events, and touching the record does not reliably refresh a relation-based usage list. After changing a pivot association, call `LaravelSitemap::mediaUsageChanged($record)` to refresh the index and record the affected sitemap model change. Wrap both operations in a `DB::transaction()` when they must be atomic. `ownerMediaChanged()` is for changes to media owned by another model; it does not refresh the record's usage list.

On cold start, model timestamps cannot reconstruct earlier deletions or unpublishing. For manual database integrations, ensure the underlying data and sitemap records use the same default database connection.

### Filament Media Library

With [Filament Media Library](https://filamentphp.com/plugins/ralphjsmit-media-library-manager)'s default `MediaLibraryItemDriver`, every file is a `MediaLibraryItem` that owns its Spatie media. Set it as the media owner and declare where a record shows items: a `MediaPicker` with a `BelongsTo` relationship stores the item key in a column, and `RichContentMedia::itemKeys()` reads the items embedded in `RichEditor` content (HTML or JSON) with the library's file plugin:

```php
// config/laravel-sitemap.php
'media_owner' => \RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryItem::class,
```

```php
use RalphJSmit\Filament\MediaLibrary\Models\MediaLibraryItem;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use SkyRaptor\LaravelSitemap\Integrations\FilamentMediaLibrary\RichContentMedia;

class Post extends Model implements UsesSitemapMedia
{
    public function sitemapMediaUsage(): array
    {
        return [MediaLibraryItem::class => [
            $this->thumbnail_id,
            ...RichContentMedia::itemKeys($this->content),
        ]];
    }
}
```

Uploads, replacements, image edits, renames and deletions in the library then re-render the posts showing the item. Use your own model class if you extend `MediaLibraryItem`. Galleries picked with a `BelongsToMany` relationship are stored in a pivot table; see the pivot note above. With the library's Spatie driver, files are Spatie media of the edited record and are tracked as owner media, except file replacement: it saves the media quietly, so it is only detected when the file has conversions.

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
