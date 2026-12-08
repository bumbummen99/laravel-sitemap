<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;
use Throwable;

/** @phpstan-import-type EntryResultRow from SitemapEntryResult */
class SitemapGenerator
{
    public function __construct(
        private readonly LaravelSitemap $sitemap,
        private readonly SitemapRenderer $renderer,
        private readonly SitemapSnapshotStore $snapshots,
        private readonly SitemapSnapshotCache $cache,
    ) {}

    /**
     * Render stale entries, then commit and publish the sitemap.
     *
     * @return array<string, string> XML files keyed by filename.
     *
     * @throws LockTimeoutException While another build is running.
     */
    public function generate(): array
    {
        return $this->cache->generationLock()->block(1, function (): array {
            // Capture the request first: changes recorded during this build stay pending for the next one.
            $rebuild = SitemapRebuild::current();
            $options = SitemapRenderOptions::fromConfiguration();
            $entries = $this->entriesByKey($this->sitemap->entries());
            $renderAll = $this->snapshots->publishedFullVersion() !== $rebuild->full_version;

            $files = $this->snapshots->commitBuild(
                array_keys($entries),
                $options,
                $rebuild->full_version,
                $this->renderOutdatedEntries($entries, $renderAll),
            );

            $this->cache->publish($files);
            $rebuild->complete();

            return $files;
        });
    }

    /**
     * Bring the sitemap up to date before serving it. While another build runs, or if this one
     * fails, serve the last published sitemap; the change stays pending for the next attempt.
     *
     * @return array<string, string>|null XML files keyed by filename, or null before the first build.
     */
    public function generateIfStale(): ?array
    {
        if (! SitemapRebuild::hasPendingRequest() && ($cached = $this->cache->cached()) !== null) {
            return $cached;
        }

        try {
            return $this->generate();
        } catch (LockTimeoutException) {
            // Another request is already rebuilding.
        } catch (Throwable $exception) {
            report($exception);
        }

        return $this->cache->cached() ?? $this->cache->restore();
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
    private function renderOutdatedEntries(array $entries, bool $renderAll): array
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
            $results[] = SitemapEntryResult::row($entryKey, $version, $this->renderer->renderEntry($entry, $deployment));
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
