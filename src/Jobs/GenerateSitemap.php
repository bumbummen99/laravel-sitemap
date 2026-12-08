<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;

/** @phpstan-import-type VersionedEntry from SitemapEntryResult */
class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const string CACHE_KEY = SitemapSnapshotCache::CACHE_KEY;

    public const string LOCK_KEY = SitemapSnapshotCache::LOCK_KEY;

    public const int LOCK_TTL_SECONDS = SitemapSnapshotCache::LOCK_TTL_SECONDS;

    private const int PAGE_VERSION_BATCH_SIZE = 500;

    public int $uniqueFor = 300;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 15;

    public function handle(
        LaravelSitemap $sitemap,
        SitemapRenderer $renderer,
        SitemapSnapshotStore $snapshotStore,
        SitemapSnapshotCache $snapshotCache,
    ): void {
        $snapshotCache->generationLock()->block(1, function () use ($sitemap, $renderer, $snapshotStore, $snapshotCache): void {
            ['requested' => $requestedVersion, 'full' => $fullVersion] = SitemapRebuild::currentVersions();
            $renderOptions = $renderer->renderOptions();
            $entriesByKey = $this->entriesByKey($sitemap->entries());
            $updatedResults = $this->renderStaleEntries($renderer, $entriesByKey, $fullVersion);
            $sitemaps = $snapshotStore->commitBuild(
                array_keys($entriesByKey),
                $renderOptions,
                $fullVersion,
                $updatedResults,
                fn (array $results): array => $renderer->renderResults($results, $renderOptions),
            );

            $snapshotCache->publish($sitemaps);
            SitemapRebuild::completeIfCurrent($requestedVersion);
        });
    }

    /**
     * @param  list<SitemapEntrySource>  $entries
     * @return array<string, SitemapEntrySource>
     */
    private function entriesByKey(array $entries): array
    {
        $keyedEntries = [];

        foreach ($entries as $entry) {
            $keyedEntries[SitemapRenderer::entryKey($entry)] ??= $entry;
        }

        return $keyedEntries;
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

        foreach (array_chunk(array_unique($pages), self::PAGE_VERSION_BATCH_SIZE) as $batch) {
            foreach (PageModification::versionsFor($batch) as $page => $version) {
                $versions[$page] = $version;
            }
        }

        return $versions;
    }
}
