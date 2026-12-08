<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;

/** @phpstan-import-type VersionedEntry from SitemapEntryResult */
class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const string CACHE_KEY = 'sitemap.xml';

    public const string LOCK_KEY = 'sitemap:generate';

    public const int LOCK_TTL_SECONDS = 120;

    private const int DATABASE_BATCH_SIZE = 500;

    private const int RESULT_WRITE_BATCH_SIZE = 50;

    public int $uniqueFor = 300;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 15;

    public function handle(): void
    {
        $cache = Cache::store(config('laravel-sitemap.cache_store'));
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS)->block(1, fn () => $this->rebuild($cache));
    }

    private function rebuild(Repository $cache): void
    {
        $rebuild = SitemapRebuild::query()->useWritePdo()->find(1);
        $requestedVersion = (int) ($rebuild?->getAttribute('requested_version') ?? 0);
        $fullVersion = (int) ($rebuild?->getAttribute('full_version') ?? 0);
        $renderer = app(SitemapRenderer::class);
        $renderOptions = $renderer->renderOptions();
        $entriesByKey = $this->configuredEntriesByKey();
        $entryKeys = array_keys($entriesByKey);
        $entryManifest = json_encode($entryKeys, JSON_THROW_ON_ERROR);
        $updatedResults = $this->renderStaleEntries($renderer, $entriesByKey, $fullVersion);
        $database = DB::connection();

        $sitemaps = $database->transaction(function () use ($database, $renderer, $entryKeys, $entryManifest, $renderOptions, $fullVersion, $updatedResults): array {
            // Restore reads hold this row while loading entry results; take it before changing them.
            $snapshot = SitemapSnapshot::query()->lockForUpdate()->find(1);

            foreach (array_chunk($updatedResults, self::RESULT_WRITE_BATCH_SIZE) as $batch) {
                $database->table('sitemap_entry_results')->upsert(
                    $batch,
                    ['entry_key'],
                    ['source_version', 'full_version', 'last_modified_at', 'url_data'],
                );
            }

            if ($snapshot === null
                || $snapshot->entry_keys !== $entryManifest
                || (int) $snapshot->full_version < $fullVersion) {
                $this->pruneObsoleteResults($entryKeys);
            }

            $database->table('sitemap_snapshots')->upsert(
                [[
                    'id' => 1,
                    'entry_keys' => $entryManifest,
                    'render_options' => json_encode($renderOptions, JSON_THROW_ON_ERROR),
                    'full_version' => $fullVersion,
                ]],
                ['id'],
                ['entry_keys', 'render_options', 'full_version'],
            );

            // Rendering must succeed before committing the new manifest and results.
            return $renderer->renderResults(SitemapEntryResult::loadInManifestOrder($entryKeys), $renderOptions);
        });

        if (! $cache->forever(self::CACHE_KEY, $sitemaps)) {
            throw new RuntimeException('Failed to cache the sitemap.');
        }

        // Leave newer requests pending if a change was recorded during this rebuild.
        SitemapRebuild::query()->whereKey(1)->where('requested_version', $requestedVersion)
            ->update(['completed_version' => $requestedVersion]);
    }

    /** @return array<string, SitemapEntrySource> */
    private function configuredEntriesByKey(): array
    {
        $entries = [];

        foreach (app(LaravelSitemap::class)->entries() as $entry) {
            $entries[SitemapRenderer::entryKey($entry)] ??= $entry;
        }

        return $entries;
    }

    /**
     * @param  array<string, SitemapEntrySource>  $entriesByKey
     * @return list<VersionedEntry>
     */
    private function renderStaleEntries(SitemapRenderer $renderer, array $entriesByKey, int $fullVersion): array
    {
        $pageVersions = $this->loadPageVersions($entriesByKey);
        $storedResults = SitemapEntryResult::loadByEntryKey(array_keys($entriesByKey));
        $updatedResults = [];

        foreach ($entriesByKey as $entryKey => $entry) {
            $page = $entry::MODIFICATION_PAGE;
            $sourceVersion = $page === null ? 0 : ($pageVersions[$page] ?? 0);
            $storedResult = $storedResults[$entryKey] ?? null;

            // Either a page change or an explicit full rebuild can invalidate a result.
            if ($storedResult !== null
                && (int) $storedResult->source_version === $sourceVersion
                && (int) $storedResult->full_version === $fullVersion) {
                continue;
            }

            $updatedResults[] = [
                ...$renderer->renderEntry($entry),
                'source_version' => $sourceVersion,
                'full_version' => $fullVersion,
            ];
        }

        return $updatedResults;
    }

    /**
     * @param  array<string, SitemapEntrySource>  $entriesByKey
     * @return array<array-key, int>
     */
    private function loadPageVersions(array $entriesByKey): array
    {
        $pages = [];

        foreach ($entriesByKey as $entry) {
            if ($entry::MODIFICATION_PAGE !== null) {
                $pages[] = $entry::MODIFICATION_PAGE;
            }
        }

        $versions = [];

        foreach (array_chunk(array_unique($pages), self::DATABASE_BATCH_SIZE) as $batch) {
            $batchVersions = PageModification::query()->useWritePdo()
                ->whereIn('page', $batch)->pluck('cache_version', 'page');

            foreach ($batchVersions as $page => $version) {
                $versions[$page] = (int) $version;
            }
        }

        return $versions;
    }

    /** @param list<string> $activeEntryKeys */
    private function pruneObsoleteResults(array $activeEntryKeys): void
    {
        // Keep the active keys out of SQL so large manifests do not exceed bind limits.
        $activeKeys = array_fill_keys($activeEntryKeys, true);
        $obsoleteKeys = [];

        foreach (DB::table('sitemap_entry_results')->pluck('entry_key') as $entryKey) {
            if (! isset($activeKeys[$entryKey])) {
                $obsoleteKeys[] = $entryKey;
            }
        }

        foreach (array_chunk($obsoleteKeys, self::DATABASE_BATCH_SIZE) as $batch) {
            DB::table('sitemap_entry_results')->whereIn('entry_key', $batch)->delete();
        }
    }
}
