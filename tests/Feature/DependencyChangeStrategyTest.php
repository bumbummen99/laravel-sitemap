<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use SkyRaptor\LaravelSitemap\Contracts\DependencyChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\HasChangeStrategies;
use SkyRaptor\LaravelSitemap\Contracts\SharedChangeStrategies;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapEntries;
use SkyRaptor\LaravelSitemap\Tests\TestCase;
use stdClass;

class DependencyChangeStrategyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loadSitemapMigrations();
    }

    public function test_integrations_can_share_dependency_strategies_and_record_revisions(): void
    {
        Queue::fake([GenerateSitemap::class]);
        $shared = new class implements SharedChangeStrategies
        {
            public string $fingerprint = 'first';

            public function fingerprint(): string
            {
                return $this->fingerprint;
            }

            public function strategies(array $own): array
            {
                return $this->fingerprint === 'first' ? [new DependencyTestStrategy([stdClass::class])] : [];
            }
        };
        $entry = new class extends SitemapEntry implements HasChangeStrategies
        {
            public function getUrl(): string
            {
                return 'https://example.test/dependency';
            }

            public function modificationPage(): ?string
            {
                return 'dependency-page';
            }

            public function changeStrategies(): array
            {
                return [];
            }
        };
        $this->app->instance($shared::class, $shared);
        $this->app->tag([$shared::class], SharedChangeStrategies::class);
        $this->app->bind($entry::class, static fn () => $entry);
        $this->app->forgetInstance(SitemapEntries::class);
        config(['laravel-sitemap.entries' => [$entry::class]]);

        $before = SitemapChanges::dependencyRevision(stdClass::class);
        $this->assertEquals([new DependencyTestStrategy([stdClass::class])], app(SitemapEntries::class)->strategies($entry));

        SitemapChanges::recordDependencyChange(stdClass::class);

        $this->assertNotSame($before, SitemapChanges::dependencyRevision(stdClass::class));
        $this->assertDatabaseHas('sitemap_changes', ['page' => 'dependency-page']);
        Queue::assertPushed(GenerateSitemap::class);

        // A changed shared configuration rebuilds the cached dependency index.
        $shared->fingerprint = 'second';

        $this->expectExceptionMessage('No sitemap pages depend on stdClass.');
        SitemapChanges::dependencyRevision(stdClass::class);
    }
}

final readonly class DependencyTestStrategy implements DependencyChangeStrategy
{
    /** @param non-empty-list<class-string> $dependencies */
    public function __construct(private array $dependencies) {}

    public function key(): string
    {
        return 'dependency-test';
    }

    public function dependencies(): array
    {
        return $this->dependencies;
    }
}
