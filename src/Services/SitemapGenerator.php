<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\KeyedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Enums\GenerationAttempt;
use SkyRaptor\LaravelSitemap\Jobs\RenderSitemapEntry;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use Throwable;

class SitemapGenerator
{
    public function __construct(
        private readonly LaravelSitemap $sitemap,
        private readonly SitemapRenderer $renderer,
        private readonly SitemapSnapshotStore $snapshots,
        private readonly SitemapLayout $layout,
        private readonly StagedUrls $staged,
        private readonly SitemapSnapshotCache $cache,
        private readonly CachedPublications $publications,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * Render what the pending changes outdate, then commit and publish the sitemap.
     *
     * @return SitemapFiles|null XML files, or null if nothing new was published: another build
     *                           published first, or no file changed.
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
     * Several entries to render as a whole are handed to parallel render jobs; the build runs once
     * they are staged. Without pending work, republish the committed snapshot if an earlier attempt
     * failed to activate it.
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

            if (count($plan->wholeRenders()) > 1) {
                foreach ($plan->wholeRenders() as $entryKey) {
                    RenderSitemapEntry::dispatch($entryKey, $plan->revision, $changes->capture());
                }

                // A sync queue has rendered them already; otherwise the last render job queues the build.
                $plan = $this->plan($changes);

                if ($plan->wholeRenders() !== []) {
                    return GenerationAttempt::Rendering;
                }
            }

            $this->build($connection, $changes, $plan);

            return $changes->isCapped() ? GenerationAttempt::Behind : GenerationAttempt::CaughtUp;
        });

        return $attempt instanceof GenerationAttempt ? $attempt : GenerationAttempt::LockHeld;
    }

    /**
     * Render one whole entry for the build of the given changes and stage its URLs, unless a build
     * has published since. Runs without the generation lock, in parallel with other entries.
     */
    public function stageEntry(string $entryKey, ?int $revision, string $capture): void
    {
        $entry = $this->entriesByKey($this->sitemap->entries())[$entryKey] ?? null;

        // A job queued before the last publication or a configuration change has nothing left to do.
        if ($entry === null || $this->snapshots->publishedRevision() !== $revision) {
            return;
        }

        $this->stage($this->connectionOutsideTransaction(), $capture, $revision, $entryKey, $entry, RenderScope::whole());
    }

    private function connectionOutsideTransaction(): Connection
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Generate the sitemap outside a database transaction.');
        }

        return $connection;
    }

    /**
     * Lock the request row and the snapshot; false when another build published since this one
     * started. Changes recorded meanwhile do not abort the build: they stay pending for the next one.
     */
    private function lockBuild(Connection $connection, ?int $revision): bool
    {
        SitemapRebuild::lockCurrent($connection);

        return $this->snapshots->lock($connection)?->revision === $revision;
    }

    /**
     * Decide what the claimed changes outdate. A changed model of an entry that lists models
     * re-renders only that model's URLs; any other change of an entry's page re-renders the entry.
     * What is staged for these changes already is never rendered again, even if it changed again
     * since: the next build renders it, and re-rendering here could starve under constant writes.
     */
    private function plan(SitemapChangeBatch $changes): BuildPlan
    {
        // Read before the snapshot: a change noted later stays pending, so it is never marked reflected.
        $changeMarker = $this->cache->changeMarker();
        $published = $this->snapshots->published();
        $options = SitemapRenderOptions::fromConfiguration();
        $entries = $this->entriesByKey($this->sitemap->entries());
        $publishedKeys = $published?->entryKeys() ?? [];
        $current = SitemapSnapshot::row(array_keys($entries), $options, 0);
        $relayout = $published !== null && $published->render_options !== $current['render_options'];
        $staged = $this->staged->stagedEntryKeys($changes->capture());
        $pending = [];

        foreach ($entries as $entryKey => $entry) {
            $whole = $changes->full || ! in_array($entryKey, $publishedKeys, true);
            $scope = isset($staged[$entryKey]) ? null : $this->scope($entry, $changes, $whole);

            if ($scope !== null) {
                $pending[$entryKey] = $scope;
            }
        }

        return new BuildPlan(
            $published?->revision,
            $options,
            $entries,
            $pending,
            array_values(array_diff($publishedKeys, array_keys($entries))),
            $relayout,
            $published === null || $relayout || $published->entry_keys !== $current['entry_keys'],
            $changeMarker,
        );
    }

    /** What the changes outdate of the entry, or null when they leave it as published. */
    private function scope(SitemapEntry $entry, SitemapChangeBatch $changes, bool $whole): ?RenderScope
    {
        $page = $entry->modificationPage();

        if ($whole) {
            return RenderScope::whole();
        }

        if ($page === null || ! $changes->changes($page)) {
            return null;
        }

        $keys = $entry instanceof KeyedSitemapEntry ? $changes->changedKeys($page, $entry->itemModel()) : null;

        return $keys === null || $keys === [] ? RenderScope::whole() : RenderScope::items($keys);
    }

    /**
     * Render and stage the plan's pending scopes, then commit and publish the sitemap while the
     * generation lock is held. Claim the changes before planning, so later ones stay pending for
     * the next build.
     */
    private function build(Connection $connection, SitemapChangeBatch $changes, BuildPlan $plan): ?SitemapFiles
    {
        foreach ($plan->pending as $entryKey => $scope) {
            if (! $this->stage($connection, $changes->capture(), $plan->revision, $entryKey, $plan->entries[$entryKey], $scope)
                && $this->snapshots->publishedRevision() !== $plan->revision) {
                return null;
            }
        }

        $committed = $connection->transaction(function () use ($connection, $changes, $plan): array|false|null {
            if (! $this->lockBuild($connection, $plan->revision)) {
                return false;
            }

            $changed = $this->layout->apply(
                $connection,
                $this->staged,
                $changes->capture(),
                $plan->removedEntryKeys,
                $plan->options,
                $plan->relayout,
            );
            $published = null;

            if ($changed !== [] || $plan->snapshotChanged) {
                $published = [
                    'revision' => $this->snapshots->commit($connection, $plan->revision, $plan->entryKeys(), $plan->options),
                    'files' => $this->layout->files($connection, $plan->options, $changed),
                ];
            }

            // Consumes only the claimed changes, so changes recorded meanwhile stay pending.
            $changes->consume($connection);
            $this->staged->discard($connection);

            return $published;
        });

        if ($committed === false) {
            return null;
        }

        if ($committed === null) {
            // The changes left every file as published, e.g. a save that changed no listed URL.
            $this->cache->reconcileIfStale();
            $this->reflectChanges($plan);

            return null;
        }

        // Staged after the commit: if it fails, readers and the next build restore the committed snapshot.
        if (! $this->cache->publish($this->publications->stage($committed['revision'], $committed['files']))) {
            return null;
        }

        $this->reflectChanges($plan);

        return $committed['files'];
    }

    /**
     * Render the scope outside any lock and stage its URLs while the build's base revision is current.
     *
     * @return bool False when a build published meanwhile or another process staged the entry first.
     */
    private function stage(Connection $connection, string $capture, ?int $revision, string $entryKey, SitemapEntry $entry, RenderScope $scope): bool
    {
        return $this->staged->stage(
            $connection,
            $capture,
            $entryKey,
            $scope,
            $this->renderer->renderUrls($entry, $scope),
            fn (): bool => $this->lockBuild($connection, $revision),
        );
    }

    /** The publication reflects every noted change only when none is pending after the commit. */
    private function reflectChanges(BuildPlan $plan): void
    {
        if (! SitemapChange::hasPending()) {
            $this->cache->reflectChanges($plan->changeMarker);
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
}
