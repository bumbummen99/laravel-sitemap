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

/** @phpstan-import-type EntryResultRow from SitemapEntryResult */
class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 15;

    public function handle(
        LaravelSitemap $sitemap,
        SitemapRenderer $renderer,
        SitemapSnapshotStore $snapshots,
        SitemapSnapshotCache $cache,
    ): void {
        $cache->generationLock()->block(1, function () use ($sitemap, $renderer, $snapshots, $cache): void {
            // Capture the request first: changes recorded during this build stay pending for the next one.
            $rebuild = SitemapRebuild::current();
            $options = SitemapRenderOptions::fromConfiguration();
            $entries = $this->entriesByKey($sitemap->entries());
            $renderAll = $snapshots->publishedFullVersion() !== $rebuild->full_version;

            $files = $snapshots->commitBuild(
                array_keys($entries),
                $options,
                $rebuild->full_version,
                $this->renderOutdatedEntries($renderer, $entries, $renderAll),
            );

            $cache->publish($files);
            $rebuild->complete();
        });
    }

    /**
     * Key entries by class so stored results survive reordering the configuration.
     *
     * @param  list<SitemapEntry>  $entries
     * @return non-empty-array<string, SitemapEntry>
     */
    private function entriesByKey(array $entries): array
    {
        if ($entries === []) {
            throw new LogicException('Configure at least one sitemap entry.');
        }

        $keyedEntries = [];

        foreach ($entries as $entry) {
            $keyedEntries[hash('sha256', $entry::class)] ??= $entry;
        }

        return $keyedEntries;
    }

    /**
     * Render entries whose modification page changed since their stored result, or every entry when $renderAll.
     *
     * @param  array<string, SitemapEntry>  $entries
     * @return list<EntryResultRow>
     */
    private function renderOutdatedEntries(SitemapRenderer $renderer, array $entries, bool $renderAll): array
    {
        $currentVersions = $this->sourceVersions($entries);
        $storedVersions = $renderAll ? [] : SitemapEntryResult::sourceVersionsFor(array_keys($entries));
        $results = [];
        $deployment = null;

        foreach ($entries as $entryKey => $entry) {
            $version = $currentVersions[$entryKey];

            if (($storedVersions[$entryKey] ?? null) === $version) {
                continue;
            }

            // All entries rendered by one build share one deployment timestamp.
            $deployment ??= DeploymentTimestamp::get();
            $results[] = SitemapEntryResult::row($entryKey, $version, $renderer->renderEntry($entry, $deployment));
        }

        return $results;
    }

    /**
     * The current revision of each entry's modification page, or 0 for entries without one.
     *
     * @param  array<string, SitemapEntry>  $entries
     * @return array<string, int>
     */
    private function sourceVersions(array $entries): array
    {
        $pages = array_map(static fn (SitemapEntry $entry): ?string => $entry->modificationPage(), $entries);
        $pageVersions = PageModification::versionsFor(array_values(array_filter($pages, is_string(...))));

        return array_map(static fn (?string $page): int => $page === null ? 0 : ($pageVersions[$page] ?? 0), $pages);
    }
}
