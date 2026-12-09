<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\PageModification;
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
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Generate the sitemap outside a database transaction.');
        }

        return $this->cache->generationLock()->block(1, function () use ($connection): ?array {
            // Capture the request first: changes recorded during this build stay pending for the next one.
            $rebuild = SitemapRebuild::current();
            $revision = $this->snapshots->publishedRevision();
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
            $staged = $connection->transaction(function () use ($connection, $rebuild, $revision, $changedResults): bool {
                if ($this->lockBuild($connection, $rebuild, $revision) === null) {
                    return false;
                }

                $this->snapshots->stageCandidateResults($connection, $rebuild->requested_version, $rebuild->full_version, $changedResults);

                return true;
            });

            if (! $staged) {
                return null;
            }

            $publicationId = $this->cache->stagePublication($files);

            try {
                $published = $connection->transaction(function () use (
                    $connection,
                    $rebuild,
                    $revision,
                    $entryKeys,
                    $options,
                    $changedResults,
                    $files,
                ): ?array {
                    $current = $this->lockBuild($connection, $rebuild, $revision);

                    if ($current === null) {
                        return null;
                    }

                    $revision = $this->snapshots->commitBuild(
                        $connection,
                        $entryKeys,
                        $options,
                        $rebuild->full_version,
                        $changedResults,
                    );
                    $current->complete();
                    $this->snapshots->discardCandidateResults($connection, $rebuild->requested_version);

                    return ['revision' => $revision, 'files' => $files];
                });
            } catch (Throwable $exception) {
                $this->cache->discardPublication($publicationId);

                throw $exception;
            }

            if ($published === null) {
                $this->cache->discardPublication($publicationId);

                return null;
            }

            $previousPublicationId = null;

            try {
                $activated = $this->snapshots->whileRevisionIsCurrent(
                    $published['revision'],
                    function () use ($published, $publicationId, &$previousPublicationId): bool {
                        $activation = $this->cache->activatePublication($published['revision'], $publicationId);

                        if (! $activation['activated']) {
                            return false;
                        }

                        $previousPublicationId = $activation['previous_publication_id'];

                        return true;
                    },
                );
            } catch (Throwable $exception) {
                $this->cache->discardPublication($publicationId);

                throw $exception;
            }

            if (! $activated) {
                $this->cache->discardPublication($publicationId);

                return null;
            }

            $this->cache->discardPublication($previousPublicationId);

            return $published['files'];
        });
    }

    private function lockBuild(Connection $connection, SitemapRebuild $rebuild, ?int $revision): ?SitemapRebuild
    {
        $current = SitemapRebuild::lockCurrent($connection);

        // The cache lock can disappear while another worker commits the same request.
        return $current->requested_version === $rebuild->requested_version
            && $this->snapshots->publishedRevision($connection) === $revision ? $current : null;
    }

    /**
     * Like generate(), but reports failures so a request can still serve the last publication.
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
