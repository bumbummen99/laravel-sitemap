<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderOptions;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotStore;
use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;

/** @phpstan-import-type VersionedEntry from SitemapEntryResult */
class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const string CACHE_KEY = SitemapSnapshotCache::CACHE_KEY;

    public const string LOCK_KEY = SitemapSnapshotCache::LOCK_KEY;

    public const int LOCK_TTL_SECONDS = SitemapSnapshotCache::LOCK_TTL_SECONDS;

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
            $renderOptions = SitemapRenderOptions::fromConfiguration();
            $entries = $sitemap->entries();

            if ($entries === []) {
                throw new LogicException('Configure at least one sitemap entry.');
            }

            $entriesByKey = $this->entriesByKey($entries);
            $publishedFullVersion = $snapshotStore->publishedFullVersion();
            $updatedResults = $this->renderStaleEntries($renderer, $entriesByKey, $fullVersion, $publishedFullVersion);
            $sitemaps = $snapshotStore->commitBuild(
                array_keys($entriesByKey),
                $renderOptions,
                $fullVersion,
                $updatedResults,
            );

            $snapshotCache->publish($sitemaps);
            SitemapRebuild::completeIfCurrent($requestedVersion);
        });
    }

    /**
     * @param  list<SitemapEntry>  $entries
     * @return array<string, SitemapEntry>
     */
    private function entriesByKey(array $entries): array
    {
        $keyedEntries = [];

        foreach ($entries as $entry) {
            $keyedEntries[hash('sha256', $entry::class)] ??= $entry;
        }

        return $keyedEntries;
    }

    /**
     * @param  array<string, SitemapEntry>  $entriesByKey
     * @return list<VersionedEntry>
     */
    private function renderStaleEntries(
        SitemapRenderer $renderer,
        array $entriesByKey,
        int $fullVersion,
        int $publishedFullVersion,
    ): array {
        $pagesByEntryKey = [];

        foreach ($entriesByKey as $entryKey => $entry) {
            $page = $entry->modificationPage();

            if ($page !== null) {
                $pagesByEntryKey[$entryKey] = $page;
            }
        }

        $pageVersions = PageModification::versionsFor(array_values($pagesByEntryKey));
        $storedVersions = SitemapEntryResult::loadVersionsByEntryKey(array_keys($entriesByKey));
        $updatedResults = [];
        $deployment = null;

        foreach ($entriesByKey as $entryKey => $entry) {
            $page = $pagesByEntryKey[$entryKey] ?? null;
            $sourceVersion = $page === null ? 0 : ($pageVersions[$page] ?? 0);

            if (
                $publishedFullVersion === $fullVersion
                && ($storedVersions[$entryKey] ?? null)?->matchesSourceVersion($sourceVersion)
            ) {
                continue;
            }

            $deployment ??= DeploymentTimestamp::get();

            $updatedResults[] = [
                'entry_key' => $entryKey,
                ...$renderer->renderEntry($entry, $deployment),
                'source_version' => $sourceVersion,
            ];
        }

        return $updatedResults;
    }
}
