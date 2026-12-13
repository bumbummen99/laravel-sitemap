<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\ChangeStrategies\FileContentHash;
use SkyRaptor\LaravelSitemap\ChangeStrategies\FileModificationTime;
use SkyRaptor\LaravelSitemap\ChangeStrategies\StaticTimestamp;
use SkyRaptor\LaravelSitemap\Contracts\ChangeStrategy;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapDependencies;
use SkyRaptor\LaravelSitemap\Services\SitemapEntries;
use SkyRaptor\LaravelSitemap\Services\SitemapEntryFingerprint;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\CallbackSitemapEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapPostsEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestEntry;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'cache.stores.sitemap' => ['driver' => 'array'],
        'laravel-sitemap.cache_store' => 'sitemap',
        'laravel-sitemap.max_tags_per_sitemap' => 2,
    ]);

    $this->loadSitemapMigrations();
    $this->createTestModelsTable();
    Queue::fake([GenerateSitemap::class]);

    $this->renderedKeys = [];
    $rendered = &$this->renderedKeys;
    $entry = new class($rendered) extends SitemapPostsEntry
    {
        /** @param list<list<string>|null> $rendered */
        public function __construct(private array &$rendered) {}

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys, $afterKey, $untilKey);
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);

    $this->travelTo(Carbon::parse('2026-01-01 UTC'));
    foreach (range(1, 4) as $ignored) {
        SitemapTestModel::query()->create(['published' => true]);
    }
    Bus::dispatchNow(new GenerateSitemap);
    $this->renderedKeys = [];
});

it('re-renders only the edited model and stores only its child sitemap and the index', function (): void {
    $segments = DB::table('sitemap_segments')->orderBy('segment')->get(['segment', 'hash', 'modified_at'])->all();
    $before = storedSitemapFiles();

    $this->travelTo(Carbon::parse('2026-01-02 UTC'));
    SitemapTestModel::query()->findOrFail(3)->touch();
    Bus::dispatchNow(new GenerateSitemap);

    $after = DB::table('sitemap_segments')->orderBy('segment')->get(['segment', 'hash', 'modified_at'])->all();
    expect($this->renderedKeys)->toBe([['3']])
        ->and($after[0])->toEqual($segments[0])
        ->and($after[1]->hash)->not->toBe($segments[1]->hash)
        ->and(array_values(array_diff(storedSitemapFiles(), $before)))->toEqualCanonicalizing(
            DB::table('sitemap_published_files')->whereIn('name', ['sitemap.xml', 'sitemap_1.xml'])->pluck('hash')->all(),
        );
    $this->get('/sitemap_1.xml')->assertOk()->assertSee('https://example.test/blog/3', false);
});

it('removes the URLs of unpublished and deleted models without rendering the others', function (): void {
    SitemapTestModel::query()->findOrFail(2)->update(['published' => false]);
    SitemapTestModel::query()->findOrFail(4)->delete();
    Bus::dispatchNow(new GenerateSitemap);
    sitemapCacheStore()->flush();

    expect(collect($this->renderedKeys)->flatten()->sort()->values()->all())->toBe(['2', '4']);
    $listed = $this->get('/sitemap_0.xml')->assertOk()->getContent().$this->get('/sitemap_1.xml')->assertOk()->getContent();
    expect($listed)->toContain('https://example.test/blog/1</loc>', 'https://example.test/blog/3</loc>')
        ->not->toContain('https://example.test/blog/2</loc>')
        ->not->toContain('https://example.test/blog/4</loc>');
});

it('lists a URL once and promotes its duplicate when the listed one is removed', function (): void {
    $posts = config('laravel-sitemap.entries')[0];
    $duplicate = new CallbackSitemapEntry(fn (): string => 'https://example.test/blog/1');
    app()->instance($duplicate::class, $duplicate);
    config(['laravel-sitemap.entries' => [$posts, $duplicate::class]]);
    Bus::dispatchNow(new GenerateSitemap);

    $locations = static fn (): string => collect(['/sitemap_0.xml', '/sitemap_1.xml', '/sitemap_2.xml'])
        ->map(fn (string $path): string => (string) test()->get($path)->getContent())->implode('');
    expect(substr_count($locations(), '<loc>https://example.test/blog/1</loc>'))->toBe(1);

    SitemapTestModel::query()->findOrFail(1)->delete();
    Bus::dispatchNow(new GenerateSitemap);

    expect(substr_count($locations(), '<loc>https://example.test/blog/1</loc>'))->toBe(1);
});

it('re-renders only the models a bulk change records by key', function (): void {
    // A bulk update fires no model events; the application records the changed keys itself.
    SitemapTestModel::query()->whereIn('id', [1, 4])->update(['updated_at' => Carbon::parse('2026-01-02 UTC')]);
    SitemapChanges::recordKeys(['posts'], SitemapTestModel::class, [1, 4]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->last());

    expect($this->renderedKeys)->toBe([['1', '4']]);
    $this->get('/sitemap.xml')->assertOk();
    $this->get('/sitemap_0.xml')->assertOk()->assertSee('2026-01-02', false);
});

it('maps a change of a related model to the listed models it outdates', function (): void {
    $rendered = &$this->renderedKeys;
    $entry = new class($rendered) extends SitemapPostsEntry
    {
        /** @param list<list<string>|null> $rendered */
        public function __construct(private array &$rendered) {}

        public function outdatedItemKeys(string $model, array $keys): ?iterable
        {
            // E.g. an author renamed on every post they wrote.
            return $model === User::class ? [2, 3] : parent::outdatedItemKeys($model, $keys);
        }

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys, $afterKey, $untilKey);
        }
    };
    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    app(SitemapGenerator::class)->generate();
    $this->renderedKeys = [];

    SitemapChanges::recordKeys(['posts'], User::class, [7]);
    Bus::dispatchNow(Queue::pushed(GenerateSitemap::class)->last());

    expect($this->renderedKeys)->toBe([['2', '3']]);
});

/** Publish the posts entry beside a fixed entry, which deployments always re-render. */
function publishBesideFixedEntry(): void
{
    $fixed = new class extends SitemapEntry
    {
        public function modificationPage(): ?string
        {
            return null;
        }

        public function getUrl(): string
        {
            return 'https://example.test/about';
        }
    };
    config([
        'laravel-sitemap.entries' => [...config('laravel-sitemap.entries'), $fixed::class],
        'laravel-sitemap.deployment_baseline' => true,
    ]);
    SitemapChanges::requestFullRebuild();
    Bus::dispatchNow(new GenerateSitemap);
    test()->renderedKeys = [];
}

/** @return list<string> */
function modelQueriesDuring(Closure $generate): array
{
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'sitemap_test_models')) {
            $queries[] = $query->sql;
        }
    });

    $generate();

    return $queries;
}

it('re-renders fixed entries on deployment without querying the models of unchanged model entries', function (): void {
    publishBesideFixedEntry();
    $this->travelTo(Carbon::parse('2026-02-01 UTC'));

    $queries = modelQueriesDuring(function (): void {
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);
    });

    expect($queries)->toBe([])
        ->and($this->renderedKeys)->toBe([]);
    $this->get('/sitemap_2.xml')->assertOk()
        ->assertSee('https://example.test/about', false)
        ->assertSee('<lastmod>2026-02-01T00:00:00+00:00</lastmod>', false);
});

it('re-renders an entry listing models on deployment only when its code fingerprint changed', function (): void {
    publishBesideFixedEntry();
    Route::get('/blog/{post}', static fn (): string => '')->name('blog.post');
    app('router')->getRoutes()->refreshNameLookups();

    $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);
    $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);

    expect($this->renderedKeys)->toBe([null]);
});

it('re-renders model URLs when a deployment strategy timestamp changes', function (): void {
    $rendered = &$this->renderedKeys;
    $entry = new class($rendered) extends SitemapPostsEntry
    {
        /** @param list<list<string>|null> $rendered */
        public function __construct(private array &$rendered) {}

        public function changeStrategies(): array
        {
            return [...parent::changeStrategies(), new StaticTimestamp(Carbon::parse(config('test.strategy_date')))];
        }

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys, $afterKey, $untilKey);
        }
    };
    config(['test.strategy_date' => '2025-12-01 UTC', 'laravel-sitemap.entries' => [$entry::class]]);
    app()->instance($entry::class, $entry);
    SitemapChanges::requestFullRebuild();
    Bus::dispatchNow(new GenerateSitemap);
    $this->renderedKeys = [];

    $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);
    expect($this->renderedKeys)->toBe([]);

    config(['test.strategy_date' => '2026-02-01 UTC']);
    $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);

    expect($this->renderedKeys)->toBe([null]);
    $this->get('/sitemap_0.xml')->assertOk()->assertSee('<lastmod>2026-02-01T00:00:00+00:00</lastmod>', false);

    $this->travelTo(Carbon::parse('2026-03-01 UTC'));
    SitemapTestModel::query()->findOrFail(1)->touch();
    Bus::dispatchNow(new GenerateSitemap);
    $this->get('/sitemap_0.xml')->assertOk()->assertSee('<lastmod>2026-03-01T00:00:00+00:00</lastmod>', false);
});

it('records event strategy changes at the configured whole-entry or model-key scope', function (bool $wholeEntry, ?string $model, ?string $key, ?array $rendered): void {
    DB::table('sitemap_changes')->delete();
    $renderedKeys = &$this->renderedKeys;

    $entry = new class($renderedKeys, $wholeEntry) extends SitemapPostsEntry
    {
        /** @param list<list<string>|null> $rendered */
        public function __construct(private array &$rendered, private bool $wholeEntry) {}

        public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
        {
            $this->rendered[] = $keys;

            return parent::urlsByItem($keys, $afterKey, $untilKey);
        }

        /** @return list<ChangeStrategy> */
        public function changeStrategies(): array
        {
            return [new EloquentModelChanges([SitemapTestModel::class], wholeEntry: $this->wholeEntry)];
        }
    };

    app()->instance($entry::class, $entry);
    config(['laravel-sitemap.entries' => [$entry::class]]);
    SitemapChanges::requestFullRebuild();
    Bus::dispatchNow(new GenerateSitemap);
    $this->renderedKeys = [];

    SitemapTestModel::query()->findOrFail(1)->update(['published' => false]);

    $change = DB::table('sitemap_changes')->where('page', 'posts')->first();
    expect($change?->model)->toBe($model)
        ->and($change?->model_key)->toBe($key);
    Bus::dispatchNow(new GenerateSitemap);
    expect($this->renderedKeys)->toBe([$rendered]);
})->with([
    'model keys' => [false, SitemapTestModel::class, '1', ['1']],
    'whole entry' => [true, null, null, null],
]);

it('ignores model events an Eloquent change strategy filters out', function (): void {
    DB::table('sitemap_changes')->delete();
    $entry = new class extends SitemapPostsEntry
    {
        public function changeStrategies(): array
        {
            return [new EloquentModelChanges([SitemapTestModel::class], when: static fn (SitemapTestModel $model): bool => (bool) $model->published)];
        }
    };
    config(['laravel-sitemap.entries' => [$entry::class]]);

    SitemapTestModel::query()->create(['published' => false]);
    expect(DB::table('sitemap_changes')->count())->toBe(0);

    $published = SitemapTestModel::query()->create(['published' => true]);
    expect(DB::table('sitemap_changes')->pluck('model_key')->all())->toBe([(string) $published->getKey()]);
});

it('resolves configured entries once for any number of model events', function (): void {
    $resolved = 0;
    app()->bind(CallbackSitemapEntry::class, function () use (&$resolved): CallbackSitemapEntry {
        $resolved++;

        return new CallbackSitemapEntry(static fn (): string => 'https://example.test/static');
    });
    config(['laravel-sitemap.entries' => [CallbackSitemapEntry::class]]);

    foreach (range(1, 3) as $ignored) {
        SitemapTestModel::query()->create(['published' => true]);
    }

    expect($resolved)->toBe(1);
});

it('reuses dependency metadata across requests and resolves only entries matching the changed model', function (): void {
    $targetResolved = 0;
    $unrelatedResolved = 0;
    $targetClass = (new class extends SitemapTestEntry {})::class;
    $unrelatedClass = (new class extends SitemapTestEntry
    {
        public function changeStrategies(): array
        {
            return [new EloquentModelChanges([User::class])];
        }

        public function modificationPage(): ?string
        {
            return 'unrelated';
        }
    })::class;

    app()->bind($targetClass, function () use (&$targetResolved, $targetClass): SitemapTestEntry {
        $targetResolved++;

        return new $targetClass;
    });
    app()->bind($unrelatedClass, function () use (&$unrelatedResolved, $unrelatedClass): SitemapTestEntry {
        $unrelatedResolved++;

        return new $unrelatedClass;
    });
    config(['laravel-sitemap.entries' => [$targetClass, $unrelatedClass]]);

    app(SitemapDependencies::class)->changesForModel(new SitemapTestModel, 'created');
    app()->forgetInstance(SitemapEntries::class);
    app(SitemapDependencies::class)->changesForModel(new SitemapTestModel, 'created');

    expect($unrelatedResolved)->toBe(1)
        ->and($targetResolved)->toBe(3);
});

it('persists content hash detection dates and changes them only when deployment observes new content', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sitemap-hash-');

    if ($path === false) {
        throw new RuntimeException('Unable to create a content hash test file.');
    }

    try {
        file_put_contents($path, 'first version');
        $rendered = &$this->renderedKeys;
        $entry = new class($path, $rendered) extends SitemapPostsEntry
        {
            /** @param list<list<string>|null> $rendered */
            public function __construct(private string $path, private array &$rendered) {}

            public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
            {
                $this->rendered[] = $keys;

                return parent::urlsByItem($keys, $afterKey, $untilKey);
            }

            /** @return list<ChangeStrategy> */
            public function changeStrategies(): array
            {
                return [new FileContentHash([$this->path])];
            }
        };
        app()->instance($entry::class, $entry);
        config(['laravel-sitemap.entries' => [$entry::class]]);

        $this->travelTo(Carbon::parse('2026-04-01 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        $state = DB::table('sitemap_artifact_states')->first();
        expect($state?->last_modified_at)->toBe('2026-04-01 00:00:00')
            ->and($this->renderedKeys)->toBe([null])
            ->and($this->get('/sitemap_0.xml')->getContent())->toContain('2026-04-01T00:00:00+00:00');

        $this->renderedKeys = [];
        $this->travelTo(Carbon::parse('2026-04-02 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);
        expect(DB::table('sitemap_artifact_states')->value('last_modified_at'))->toBe('2026-04-01 00:00:00')
            ->and($this->renderedKeys)->toBe([]);

        file_put_contents($path, 'second version');
        $this->renderedKeys = [];
        $this->travelTo(Carbon::parse('2026-04-03 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        expect(DB::table('sitemap_artifact_states')->value('last_modified_at'))->toBe('2026-04-03 00:00:00')
            ->and($this->renderedKeys)->toBe([null])
            ->and($this->get('/sitemap_0.xml')->getContent())->toContain('2026-04-03T00:00:00+00:00');
    } finally {
        unlink($path);
    }
});

/** @return class-string<SitemapEntry> */
function contentHashEntry(string $url, string $path): string
{
    $entry = new class($url, $path) extends SitemapEntry
    {
        public function __construct(private string $url, private string $path) {}

        public function getUrl(): string
        {
            return $this->url;
        }

        /** @return list<ChangeStrategy> */
        public function changeStrategies(): array
        {
            return [new FileContentHash([$this->path])];
        }
    };
    app()->instance($entry::class, $entry);

    return $entry::class;
}

it('fails explicitly when an entry source file cannot be hashed', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sitemap-source-');

    if ($path === false) {
        throw new RuntimeException('Unable to create an entry source test file.');
    }

    /** @var class-string<SitemapEntry> $class */
    $class = 'SitemapFingerprintUnavailable'.bin2hex(random_bytes(6));
    $source = '<?php class '.$class.' extends \\SkyRaptor\\LaravelSitemap\\Entries\\SitemapEntry { public function getUrl(): string { return "https://example.test/unavailable"; } }';

    try {
        if (file_put_contents($path, $source) === false) {
            throw new RuntimeException('Unable to write the entry source test file.');
        }

        require $path;
        $entry = new $class;

        if (! unlink($path)) {
            throw new RuntimeException('Unable to remove the entry source test file.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("Sitemap entry source [{$path}] must be a readable file.");

        app(SitemapEntryFingerprint::class)->of($entry);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('reads all file states with one query and stores a file shared by entries once', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sitemap-shared-');

    if ($path === false) {
        throw new RuntimeException('Unable to create a shared content test file.');
    }

    try {
        file_put_contents($path, 'shared');
        config(['laravel-sitemap.entries' => [
            contentHashEntry('https://example.test/a', $path),
            contentHashEntry('https://example.test/b', $path),
            contentHashEntry('https://example.test/c', $path),
        ]]);
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'sitemap_artifact_states')) {
                $reads++;
            }
        });

        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        expect($reads)->toBe(1)
            ->and(DB::table('sitemap_artifact_states')->count())->toBe(1);
    } finally {
        unlink($path);
    }
});

it('keeps content hash dates when the same file is deployed from another release directory', function (): void {
    $releases = [sys_get_temp_dir().'/sitemap-release-'.uniqid().'-1', sys_get_temp_dir().'/sitemap-release-'.uniqid().'-2'];
    $basePath = app()->basePath();

    foreach ($releases as $release) {
        mkdir($release);
        file_put_contents($release.'/about.md', 'about');
    }

    try {
        $this->travelTo(Carbon::parse('2026-04-01 UTC'));
        app()->setBasePath($releases[0]);
        config(['laravel-sitemap.entries' => [contentHashEntry('https://example.test/about', $releases[0].'/about.md')]]);
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        $this->travelTo(Carbon::parse('2026-04-02 UTC'));
        app()->setBasePath($releases[1]);
        config(['laravel-sitemap.entries' => [contentHashEntry('https://example.test/about', $releases[1].'/about.md')]]);
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        expect(DB::table('sitemap_artifact_states')->pluck('last_modified_at')->all())->toBe(['2026-04-01 00:00:00']);
    } finally {
        app()->setBasePath($basePath);

        foreach ($releases as $release) {
            unlink($release.'/about.md');
            rmdir($release);
        }
    }
});

it('skips change detection for a release that was already synchronized', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sitemap-release-');

    if ($path === false) {
        throw new RuntimeException('Unable to create a release test file.');
    }

    try {
        file_put_contents($path, 'first');
        config(['laravel-sitemap.entries' => [contentHashEntry('https://example.test/release', $path)], 'laravel-sitemap.release' => 'abc123']);
        $this->travelTo(Carbon::parse('2026-04-01 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        file_put_contents($path, 'second');
        $this->travelTo(Carbon::parse('2026-04-02 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])
            ->expectsOutputToContain('Release [abc123] is already synchronized.')
            ->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);
        expect(DB::table('sitemap_artifact_states')->value('last_modified_at'))->toBe('2026-04-01 00:00:00');

        config(['laravel-sitemap.release' => 'def456']);
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);
        expect(DB::table('sitemap_artifact_states')->value('last_modified_at'))->toBe('2026-04-02 00:00:00');
    } finally {
        unlink($path);
    }
});

it('re-renders keyed entries when a deployment dependency file changes its modification time', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sitemap-mtime-');

    if ($path === false) {
        throw new RuntimeException('Unable to create a file modification test file.');
    }

    try {
        touch($path, strtotime('2026-06-01 UTC'));
        $rendered = &$this->renderedKeys;
        $entry = new class($path, $rendered) extends SitemapPostsEntry
        {
            /** @param list<list<string>|null> $rendered */
            public function __construct(private string $path, private array &$rendered) {}

            public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
            {
                $this->rendered[] = $keys;

                return parent::urlsByItem($keys, $afterKey, $untilKey);
            }

            /** @return list<ChangeStrategy> */
            public function changeStrategies(): array
            {
                return [new FileModificationTime([$this->path])];
            }
        };

        app()->instance($entry::class, $entry);
        config(['laravel-sitemap.entries' => [$entry::class]]);
        SitemapChanges::requestFullRebuild();
        Bus::dispatchNow(new GenerateSitemap);
        $this->renderedKeys = [];

        touch($path, strtotime('2026-06-02 UTC'));
        $this->artisan('sitemap:generate', ['--deployment' => true])->assertSuccessful();
        Bus::dispatchNow(new GenerateSitemap);

        expect($this->renderedKeys)->toBe([null])
            ->and($this->get('/sitemap_0.xml')->getContent())->toContain('2026-06-02T00:00:00+00:00');
    } finally {
        unlink($path);
    }
});

it('re-renders only the requested entry without changing its page date', function (): void {
    $page = DB::table('sitemap_page_modifications')->where('page', 'posts')->first();

    $this->travelTo(Carbon::parse('2026-02-01 UTC'));
    $this->artisan('sitemap:generate', ['--entry' => [config('laravel-sitemap.entries')[0]]])->assertSuccessful();
    Bus::dispatchNow(new GenerateSitemap);

    expect($this->renderedKeys)->toBe([null])
        ->and(DB::table('sitemap_page_modifications')->where('page', 'posts')->first())->toEqual($page);
    $this->artisan('sitemap:generate', ['--entry' => ['App\\Missing']])
        ->expectsOutput('The sitemap entry [App\\Missing] is not configured.')
        ->assertFailed();
});
