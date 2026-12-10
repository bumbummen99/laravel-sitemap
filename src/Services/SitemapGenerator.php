<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Enums\BuildStep;
use SkyRaptor\LaravelSitemap\Enums\GenerationAttempt;
use SkyRaptor\LaravelSitemap\Jobs\RenderSitemapEntry;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use Throwable;

/**
 * Runs builds: plans one from the pending changes, renders what it outdates, applies it step by
 * step and publishes it. The generation lock lets one process at a time advance the build, while
 * render jobs may render its entries in parallel.
 */
class SitemapGenerator
{
    public function __construct(
        private readonly SitemapPlanner $planner,
        private readonly SitemapBuildStore $builds,
        private readonly SitemapBuildSteps $steps,
        private readonly StagedUrls $staged,
        private readonly SitemapSnapshotStore $snapshots,
        private readonly SitemapLayout $layout,
        private readonly SitemapSnapshotCache $cache,
        private readonly CachedPublications $publications,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * Finish the build in progress, if any, then build and publish the pending changes.
     *
     * @return SitemapFiles|null The newest XML files this call published, or null if no file changed.
     *
     * @throws LockTimeoutException While another process advances the build.
     */
    public function generate(): ?SitemapFiles
    {
        $connection = $this->connectionOutsideTransaction();

        $published = $this->cache->generationLock()->get(function () use ($connection): array {
            $current = $this->builds->current();
            $resumed = $current === null ? null : $this->complete($connection, $current->id);

            return [$this->complete($connection, $this->planner->start($connection)->id) ?? $resumed];
        });

        return is_array($published) ? $published[0] : throw new LockTimeoutException('Another process is building the sitemap.');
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
            // Another process is already building.
        } catch (Throwable $exception) {
            report($exception);
        }

        return null;
    }

    /**
     * Advance the pending work for a queued job until the deadline, without waiting for another
     * process. Several entries to render as a whole are handed to parallel render jobs. Without
     * pending work, republish the committed snapshot if an earlier attempt failed to activate it.
     *
     * @param  float|null  $deadline  A microtime() after which no further batch starts.
     */
    public function tryGeneratePending(?float $deadline = null): GenerationAttempt
    {
        $connection = $this->connectionOutsideTransaction();

        $attempt = $this->cache->generationLock()->get(function () use ($connection, $deadline): GenerationAttempt {
            $build = $this->builds->current();

            if ($build === null) {
                if (! SitemapChange::hasPending() && $this->snapshots->publishedRevision() !== null) {
                    $this->cache->reconcileIfStale();

                    return GenerationAttempt::CaughtUp;
                }

                $build = $this->planner->start($connection);
            }

            if (! $this->advance($connection, $build->id, $deadline, parallel: true)) {
                return self::expired($deadline) ? GenerationAttempt::Behind : GenerationAttempt::Rendering;
            }

            $this->publish($connection, $build->id);

            return SitemapChange::hasPending() ? GenerationAttempt::Behind : GenerationAttempt::CaughtUp;
        });

        return $attempt instanceof GenerationAttempt ? $attempt : GenerationAttempt::LockHeld;
    }

    /**
     * Render one outdated entry of the build until the deadline. Runs without the generation lock,
     * in parallel with other entries.
     *
     * @return bool Whether the entry is rendered, or the build is no longer in progress.
     */
    public function renderEntry(string $build, string $entryKey, ?float $deadline = null): bool
    {
        $connection = $this->connectionOutsideTransaction();

        return $this->staged->render($connection, $build, $entryKey, $this->planner->entries()[$entryKey] ?? null, $deadline)
            || $this->builds->current()?->id !== $build;
    }

    private function complete(Connection $connection, string $build): ?SitemapFiles
    {
        return $this->advance($connection, $build, null, parallel: false) ? $this->publish($connection, $build) : null;
    }

    /**
     * Render and apply the build batch by batch until it is ready to publish or the deadline passes.
     * At least one batch runs, so every attempt makes progress however short its budget.
     *
     * @return bool Whether it is ready to publish.
     */
    private function advance(Connection $connection, string $build, ?float $deadline, bool $parallel): bool
    {
        do {
            // Rendered first, so the step lock never waits for a render in progress.
            if ($this->builds->unrenderedEntries() !== [] && ! $this->render($connection, $build, $deadline, $parallel)) {
                return false;
            }

            $step = $this->steps->run($connection, $build);

            if ($step === null || $step === BuildStep::Publish) {
                return $step !== null;
            }
        } while (! self::expired($deadline));

        return false;
    }

    /**
     * Render the outdated entries; entries to render as a whole go to parallel render jobs when
     * there are several.
     *
     * @return bool Whether every entry is rendered.
     */
    private function render(Connection $connection, string $build, ?float $deadline, bool $parallel): bool
    {
        $entries = $this->planner->entries();
        // In configuration order; an entry removed from it meanwhile comes last.
        $unrendered = array_replace(array_intersect_key($entries, $this->builds->unrenderedEntries()), $this->builds->unrenderedEntries());
        $wholeEntries = array_keys(array_filter($unrendered));
        $delegated = $parallel && count($wholeEntries) > 1;

        if ($delegated) {
            foreach ($wholeEntries as $entryKey) {
                RenderSitemapEntry::dispatch($build, $entryKey);
            }

            // A sync queue has rendered them already.
            $unrendered = array_intersect_key($unrendered, $this->builds->unrenderedEntries());
        }

        foreach ($unrendered as $entryKey => $whole) {
            if (! ($delegated && $whole) && ! $this->staged->render($connection, $build, $entryKey, $entries[$entryKey] ?? null, $deadline)) {
                return false;
            }
        }

        return $this->builds->unrenderedEntries() === [];
    }

    /**
     * Commit the snapshot if the build changed anything, consume its changes and finish it, then
     * point readers at the new files.
     *
     * @return SitemapFiles|null The new XML files, or null when no file changed.
     */
    private function publish(Connection $connection, string $build): ?SitemapFiles
    {
        $finished = $connection->transaction(function () use ($connection, $build): ?array {
            $current = $this->builds->lock($connection, $build);

            if ($current?->step !== BuildStep::Publish) {
                return null;
            }

            $snapshot = $this->snapshots->lock($connection);

            if ($snapshot?->revision !== $current->revision) {
                throw new LogicException('The published sitemap changed while it was built.');
            }

            $planned = SitemapSnapshot::row($current->entryKeys, $current->options, 0);
            $commit = $current->changed
                || $snapshot === null
                || $snapshot->entry_keys !== $planned['entry_keys']
                || $snapshot->render_options !== $planned['render_options'];
            $publication = $current->publication ?? PublicationId::forRevision(($current->revision ?? 0) + 1);

            if ($commit) {
                $this->snapshots->commit($connection, $current->revision, $current->entryKeys, $current->options, $publication);
            }

            $committed = $commit ? ['publication' => $publication, 'files' => $this->layout->files($connection, $current->options)] : null;

            // Consumes only the claimed changes, so changes recorded meanwhile stay pending.
            SitemapChange::claimed($current->capture)->consume($connection);
            $this->builds->finish($connection);

            return ['build' => $current, 'committed' => $committed];
        });

        if ($finished === null) {
            return null;
        }

        /** @var SitemapBuild $finishedBuild */
        $finishedBuild = $finished['build'];

        if ($finished['committed'] === null) {
            // The changes left every file as published, e.g. a save that changed no listed URL.
            $this->cache->discardPublication($finishedBuild->publication);
            $this->cache->reconcileIfStale();
            $this->reflectChanges($finishedBuild);

            return null;
        }

        ['publication' => $publication, 'files' => $files] = $finished['committed'];

        // Stored after the commit: if it fails, readers and the next build restore the committed snapshot.
        try {
            $this->publications->store($publication, $files);
        } catch (Throwable $exception) {
            $this->cache->discardPublication($publication);

            throw $exception;
        }

        if (! $this->cache->publish($publication)) {
            return null;
        }

        $this->reflectChanges($finishedBuild);

        return $files;
    }

    /** The publication reflects every noted change only when none is pending after the commit. */
    private function reflectChanges(SitemapBuild $build): void
    {
        if (! SitemapChange::hasPending()) {
            $this->cache->reflectChanges($build->changeMarker);
        }
    }

    private static function expired(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }

    private function connectionOutsideTransaction(): Connection
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Generate the sitemap outside a database transaction.');
        }

        return $connection;
    }
}
