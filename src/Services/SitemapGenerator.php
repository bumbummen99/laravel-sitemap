<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Enums\GenerationAttempt;
use SkyRaptor\LaravelSitemap\Jobs\RenderSitemapEntry;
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
     * @return SitemapFiles|null XML files, or null if nothing new was published: another build
     *                           published first, or no entry changed.
     *
     * @throws LockTimeoutException While another build is running.
     */
    public function generate(): ?SitemapFiles
    {
        $connection = $this->connectionOutsideTransaction();

        return $this->cache->generationLock()->block(1, function () use ($connection): ?SitemapFiles {
            $changes = SitemapChange::capture();

            return $this->build($connection, $changes, $this->plan($changes));
        });
    }

    /**
     * Build at most one batch of pending work for a queued job without waiting for another build.
     * Several outdated entries are handed to parallel render jobs; the build runs once they are
     * staged. Without pending work, republish the committed snapshot if an earlier attempt failed
     * to activate it.
     */
    public function tryGeneratePending(): GenerationAttempt
    {
        $connection = $this->connectionOutsideTransaction();

        $attempt = $this->cache->generationLock()->get(function () use ($connection): GenerationAttempt {
            if (! SitemapChange::hasPending() && $this->snapshots->publishedRevision() !== null) {
                $this->cache->reconcileIfStale();

                return GenerationAttempt::CaughtUp;
            }

            $changes = SitemapChange::capture();
            $plan = $this->plan($changes);

            if (count($plan->outdated) > 1) {
                foreach (array_keys($plan->outdated) as $entryKey) {
                    RenderSitemapEntry::dispatch($entryKey, $plan->revision, $changes->capture(), $plan->fullVersion);
                }

                // A sync queue has rendered them already; otherwise the last render job queues the build.
                $plan = $this->plan($changes);

                if ($plan->outdated !== []) {
                    return GenerationAttempt::Rendering;
                }
            }

            $this->build($connection, $changes, $plan);

            return $changes->isCapped() ? GenerationAttempt::Behind : GenerationAttempt::CaughtUp;
        });

        return $attempt instanceof GenerationAttempt ? $attempt : GenerationAttempt::LockHeld;
    }

    /**
     * Render one entry for the build of the given changes and stage the result, unless a build
     * has published since. Runs without the generation lock, in parallel with other entries.
     */
    public function stageEntry(string $entryKey, ?int $revision, string $capture, int $fullVersion): void
    {
        $entry = $this->entriesByKey($this->sitemap->entries())[$entryKey] ?? null;

        // A job queued before the last publication or a configuration change has nothing left to do.
        if ($entry === null || $this->snapshots->publishedRevision() !== $revision) {
            return;
        }

        $connection = $this->connectionOutsideTransaction();
        $version = $this->sourceVersions([$entryKey => $entry])[$entryKey];
        $rendered = [SitemapEntryResult::row($entryKey, $version, $this->renderer->renderEntry($entry))];

        try {
            $results = $this->snapshots->persistEntryData($connection, $rendered);
            $staged = $connection->transaction(function () use ($connection, $revision, $capture, $fullVersion, $results): bool {
                if (! $this->lockBuild($connection, $revision)) {
                    return false;
                }

                $this->snapshots->stageCandidateResults($connection, $capture, $fullVersion, $results);

                return true;
            });
        } catch (Throwable $exception) {
            $this->snapshots->discardEntryData($connection, $rendered);

            throw $exception;
        }

        if (! $staged) {
            $this->snapshots->discardEntryData($connection, $rendered);
        }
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

    /**
     * Decide which entries the claimed changes outdate. Page versions count every committed
     * change, claimed or not, so the build reflects all of them even when it claims only some.
     * A result staged for these changes is always reused, even if its page changed again since:
     * the next build renders it again, and re-rendering here could starve under constant writes.
     */
    private function plan(SitemapChangeBatch $changes): BuildPlan
    {
        // Read before page versions: a change noted later marks this build's publication outdated.
        $changeMarker = $this->cache->changeMarker();
        $revision = $this->snapshots->publishedRevision();
        $fullVersion = $this->snapshots->publishedFullVersion() + ($changes->full ? 1 : 0);
        $entries = $this->entriesByKey($this->sitemap->entries());
        $renderAll = $changes->full || $revision === null;
        $versions = $this->sourceVersions($entries);
        $storedVersions = $renderAll ? [] : SitemapEntryResult::sourceVersionsFor(array_keys($entries));
        $candidates = [];

        foreach ($this->snapshots->candidateResultsFor($changes->capture(), $fullVersion, array_keys($entries)) as $candidate) {
            $candidates[$candidate['entry_key']] = $candidate;
        }

        $staged = [];
        $outdated = [];
        $current = true;

        foreach ($versions as $entryKey => $version) {
            if (isset($candidates[$entryKey])) {
                $staged[] = $candidates[$entryKey];
                $current = $current && $candidates[$entryKey]['source_version'] === $version;
            } elseif (($storedVersions[$entryKey] ?? null) !== $version) {
                $outdated[$entryKey] = $version;
            }
        }

        return new BuildPlan(
            $revision,
            $fullVersion,
            $renderAll,
            SitemapRenderOptions::fromConfiguration(),
            $entries,
            $staged,
            $outdated,
            $changeMarker,
            $current,
        );
    }

    /**
     * Render the plan's outdated entries, then commit and publish the sitemap while the generation
     * lock is held. Claim the changes before planning, so later ones stay pending for the next build.
     */
    private function build(Connection $connection, SitemapChangeBatch $changes, BuildPlan $plan): ?SitemapFiles
    {
        $changedResults = $plan->staged;

        foreach ($plan->outdated as $entryKey => $version) {
            $changedResults[] = SitemapEntryResult::row($entryKey, $version, $this->renderer->renderEntry($plan->entries[$entryKey]));
        }

        if ($changedResults === [] && ! $plan->renderAll && $this->snapshots->publishes($plan->entryKeys(), $plan->options)) {
            $this->consumeUnchanged($connection, $changes, $plan);

            return null;
        }

        $revision = $plan->revision;
        $fullVersion = $plan->fullVersion;
        $entryKeys = $plan->entryKeys();
        $options = $plan->options;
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

                $this->snapshots->discardOtherCandidates($connection, $changes->capture());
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

                // Consumes only the claimed changes, so changes recorded meanwhile stay pending.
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

        if (! $this->cache->publish($publicationId)) {
            return null;
        }

        if ($plan->reflectsChangeMarker()) {
            $this->cache->reflectChanges($plan->changeMarker);
        }

        return $files;
    }

    /**
     * The changes outdate no entry, e.g. the rest of a backlog an earlier build already reflected:
     * consume them without republishing an identical sitemap.
     */
    private function consumeUnchanged(Connection $connection, SitemapChangeBatch $changes, BuildPlan $plan): void
    {
        $consumed = $connection->transaction(function () use ($connection, $changes, $plan): bool {
            if (! $this->lockBuild($connection, $plan->revision)) {
                return false;
            }

            $changes->consume($connection);
            $this->snapshots->discardCandidateResults($connection);

            return true;
        });

        if ($consumed) {
            $this->cache->reconcileIfStale();

            if ($plan->reflectsChangeMarker()) {
                $this->cache->reflectChanges($plan->changeMarker);
            }
        }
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
