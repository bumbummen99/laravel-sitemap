<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use Throwable;

/** @phpstan-import-type EntryResultRow from SitemapEntryResult */
class SitemapGenerator
{
    public function __construct(
        private readonly LaravelSitemap $sitemap,
        private readonly SitemapRenderer $renderer,
        private readonly SitemapSnapshotStore $snapshots,
        private readonly SitemapSnapshotCache $cache,
        private readonly CachedPublications $publications,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * Render stale entries, then commit and publish the sitemap.
     *
     * @return SitemapFiles|null XML files, or null if another build published first.
     *
     * @throws LockTimeoutException While another build is running.
     */
    public function generate(): ?SitemapFiles
    {
        $connection = $this->connectionOutsideTransaction();

        return $this->cache->generationLock()->block(1, fn (): ?SitemapFiles => $this->generateLocked($connection));
    }

    /**
     * Generate pending work for a queued job without waiting for another build. Without pending
     * work, republish the committed snapshot if an earlier attempt failed to activate it.
     *
     * @return bool False only when another process currently holds the generation lock.
     */
    public function tryGeneratePending(): bool
    {
        $connection = $this->connectionOutsideTransaction();

        return $this->cache->generationLock()->get(function () use ($connection): bool {
            if (SitemapChange::hasPending() || $this->snapshots->publishedRevision() === null) {
                $this->generateLocked($connection);
            } else {
                $this->cache->reconcileIfStale();
            }

            return true;
        });
    }

    private function connectionOutsideTransaction(): Connection
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Generate the sitemap outside a database transaction.');
        }

        return $connection;
    }

    /** Lock the request row; false when another build published since this one started. */
    private function lockBuild(Connection $connection, ?int $revision): bool
    {
        SitemapRebuild::lockCurrent($connection);

        // The cache lock can disappear while another worker commits. Changes recorded during this
        // build do not abort it: they stay pending, and their entries render next time.
        return $this->snapshots->publishedRevision($connection) === $revision;
    }

    /** Compact the change log unless a build is running; a running build drains it instead. */
    public function compactChanges(): void
    {
        $this->cache->generationLock()->get(fn () => SitemapChange::compact($this->database->connection()));
    }

    /** Render stale entries, then commit and publish the sitemap while the generation lock is held. */
    private function generateLocked(Connection $connection): ?SitemapFiles
    {
        // Capture changes before reading page versions: later ones stay pending for the next build.
        $changes = SitemapChange::capture();
        $revision = $this->snapshots->publishedRevision();
        $fullVersion = $this->snapshots->publishedFullVersion() + ($changes->full ? 1 : 0);
        $options = SitemapRenderOptions::fromConfiguration();
        $entries = $this->entriesByKey($this->sitemap->entries());
        $renderAll = $changes->full || $revision === null;
        $entryKeys = array_keys($entries);
        $candidateResults = $this->snapshots->candidateResultsFor($changes->capture(), $fullVersion, $entryKeys);
        $changedResults = $this->renderOutdatedEntries($entries, $renderAll, $candidateResults);
        $files = $this->renderer->assemble(
            SitemapEntryResult::renderedInOrder($entryKeys, $connection->getNameWithReadWriteType(), $changedResults),
            $options,
        );
        $renderedResults = $changedResults;

        try {
            $changedResults = $this->snapshots->persistEntryData($connection, $renderedResults);
            $staged = $connection->transaction(function () use ($connection, $changes, $revision, $fullVersion, $changedResults): bool {
                if (! $this->lockBuild($connection, $revision)) {
                    return false;
                }

                $this->snapshots->stageCandidateResults($connection, $changes->capture(), $fullVersion, $changedResults);

                return true;
            });
        } catch (Throwable $exception) {
            $this->snapshots->discardEntryData($connection, $renderedResults);

            throw $exception;
        }

        if (! $staged) {
            // Another build published meanwhile; no candidate references the chunks written above.
            $this->snapshots->discardEntryData($connection, $renderedResults);

            return null;
        }

        // The build commits the revision after the locked base revision, so the payload is named for it up front.
        $publicationId = $this->publications->stage(($revision ?? 0) + 1, $files);

        try {
            $committed = $connection->transaction(function () use (
                $connection,
                $changes,
                $revision,
                $fullVersion,
                $entryKeys,
                $options,
                $changedResults,
                $publicationId,
            ): bool {
                if (! $this->lockBuild($connection, $revision)) {
                    return false;
                }

                if ($this->snapshots->commitBuild($connection, $entryKeys, $options, $fullVersion, $changedResults) !== $publicationId->revision) {
                    throw new LogicException('The sitemap snapshot revision does not match the staged publication.');
                }

                // Consumes only the captured changes, so changes recorded meanwhile stay pending.
                $changes->consume($connection);
                $this->snapshots->discardCandidateResults($connection);

                return true;
            });
        } catch (Throwable $exception) {
            $this->cache->discardPublication($publicationId);

            throw $exception;
        }

        if (! $committed) {
            $this->cache->discardPublication($publicationId);

            return null;
        }

        return $this->cache->publish($publicationId) ? $files : null;
    }

    /**
     * Like generate(), but reports failures so a request can still serve the last publication.
     *
     * @return SitemapFiles|null The new XML files, or null when nothing was published.
     */
    public function tryGenerate(): ?SitemapFiles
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

            $results[] = SitemapEntryResult::row($entryKey, $version, $this->renderer->renderEntry($entry));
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
