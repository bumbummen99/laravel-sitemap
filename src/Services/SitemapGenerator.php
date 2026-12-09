<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DatabaseManager;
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
        private readonly DatabaseManager $database,
    ) {}

    /**
     * Render stale entries, then commit and publish the sitemap.
     *
     * @return array<string, string>|null XML files, or null if a newer request superseded this build.
     *
     * @throws LockTimeoutException While another build is running.
     */
    public function generate(): ?array
    {
        return $this->cache->generationLock()->block(1, function (): ?array {
            // Capture the request first: changes recorded during this build stay pending for the next one.
            $rebuild = SitemapRebuild::current();
            $options = SitemapRenderOptions::fromConfiguration();
            $entries = $this->entriesByKey($this->sitemap->entries());
            $renderAll = $this->snapshots->publishedFullVersion() !== $rebuild->full_version;
            $entryKeys = array_keys($entries);
            $candidateResults = $this->snapshots->candidateResultsFor(
                $rebuild->requested_version,
                $rebuild->full_version,
                $entryKeys,
            );
            $changedResults = $this->renderOutdatedEntries($entries, $renderAll, $candidateResults);
            $renderedEntries = SitemapEntryResult::renderedInOrder(
                $entryKeys,
                $this->database->connection()->getNameWithReadWriteType(),
                $changedResults,
            );
            $files = $this->renderer->assemble($renderedEntries, $options);
            $this->snapshots->stageCandidateResults(
                $rebuild->requested_version,
                $rebuild->full_version,
                $changedResults,
            );
            $publicationId = $this->cache->stagePublication($files);

            $connection = $this->database->connection();
            $previousPublicationId = null;

            try {
                $published = $connection->transaction(function () use (
                    $connection,
                    $rebuild,
                    $entryKeys,
                    $options,
                    $changedResults,
                    $files,
                    $publicationId,
                    &$previousPublicationId,
                ): ?array {
                    $current = SitemapRebuild::lockCurrent($connection);

                    if ($current->requested_version !== $rebuild->requested_version) {
                        $this->snapshots->discardCandidateResults($connection, $rebuild->requested_version);

                        return null;
                    }

                    $revision = $this->snapshots->commitBuild(
                        $connection,
                        $entryKeys,
                        $options,
                        $rebuild->full_version,
                        $changedResults,
                    );
                    $previousPublicationId = $this->cache->activatePublication($revision, $publicationId);
                    $current->complete();
                    $this->snapshots->discardCandidateResults($connection, $rebuild->requested_version);

                    return $files;
                });
            } catch (Throwable $exception) {
                $this->cache->discardPublication($publicationId);

                throw $exception;
            }

            if ($published === null) {
                $this->cache->discardPublication($publicationId);
            } else {
                $this->cache->discardPublication($previousPublicationId);
            }

            return $published;
        });
    }

    /**
     * Like generate(), but a running build or a failure leaves the published sitemap in place;
     * the change stays pending for the next attempt.
     *
     * @return array<string, string>|null The new XML files, or null when nothing was published.
     */
    public function tryGenerate(): ?array
    {
        try {
            return $this->generate();
        } catch (LockTimeoutException) {
            // Another process is already rebuilding.
        } catch (Throwable $exception) {
            report($exception);
        }

        return null;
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
     * @param  list<EntryResultRow>  $candidateResults
     * @return list<EntryResultRow>
     */
    private function renderOutdatedEntries(array $entries, bool $renderAll, array $candidateResults): array
    {
        $currentVersions = $this->sourceVersions($entries);
        $storedVersions = $renderAll ? [] : SitemapEntryResult::sourceVersionsFor(array_keys($entries));
        $candidateResultsByKey = [];

        foreach ($candidateResults as $candidate) {
            $candidateResultsByKey[$candidate['entry_key']] = $candidate;
        }

        $results = [];
        $deployment = null;

        foreach ($entries as $entryKey => $entry) {
            $version = $currentVersions[$entryKey];
            $candidate = $candidateResultsByKey[$entryKey] ?? null;

            if ($candidate !== null && $candidate['source_version'] === $version) {
                $results[] = $candidate;

                continue;
            }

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
