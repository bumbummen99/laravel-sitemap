<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use SkyRaptor\LaravelSitemap\Enums\BuildStep;
use Throwable;

/**
 * @internal Applies a rendered build to the stored URLs and the child sitemaps, one bounded batch
 * per transaction. Each batch records the position after it under the build's row lock, so a
 * build of any size resumes exactly where any process stopped and never applies a batch twice.
 */
class SitemapBuildSteps
{
    public function __construct(
        private readonly SitemapBuildStore $builds,
        private readonly SitemapLayout $layout,
        private readonly StagedUrls $staged,
        private readonly CachedPublications $publications,
        private readonly DurableSitemapFiles $files,
    ) {}

    /**
     * Run the next batch of the build.
     *
     * @return BuildStep|null The step after it, or null when the build is no longer in progress.
     */
    public function run(Connection $connection, string $build): ?BuildStep
    {
        $current = $this->builds->current();

        if ($current?->id === $build && $current->step === BuildStep::Assemble) {
            return $this->assemble($connection, $current);
        }

        return $this->locked($connection, $build, fn (SitemapBuild $current): array => match ($current->step) {
            BuildStep::Render => $this->finishRender($connection, $current),
            BuildStep::Reset => $this->continued($connection, $current, $this->layout->reset($connection, $current->cursor)),
            BuildStep::Insert => $this->continued($connection, $current, $this->layout->insert($connection, (string) $current->entryKey, $current->cursor)),
            BuildStep::Delete => $this->continued($connection, $current, $this->delete($connection, $current)),
            BuildStep::Remove => $this->continued($connection, $current, $this->layout->remove($connection, (string) $current->entryKey) ? null : 0),
            BuildStep::Discard => $this->continued($connection, $current, $this->staged->discard($connection, (string) $current->entryKey) ? null : 0),
            BuildStep::Place => $this->continued($connection, $current, $this->layout->place($connection, $current->options) ? null : 0),
            // Another process moved the build on since it was read; the next run assembles.
            BuildStep::Assemble, BuildStep::Publish => self::position($current),
        });
    }

    /**
     * Run a batch in one transaction under the build's row lock and record the position after it.
     *
     * @param  callable(SitemapBuild): array{BuildStep, string|null, int}  $batch
     */
    private function locked(Connection $connection, string $build, callable $batch): ?BuildStep
    {
        return $connection->transaction(function () use ($connection, $build, $batch): ?BuildStep {
            $current = $this->builds->lock($connection, $build);

            if ($current === null) {
                return null;
            }

            $position = $batch($current);

            if ($position !== self::position($current)) {
                $this->builds->advance($connection, ...$position);
            }

            return $position[0];
        });
    }

    /** @return array{BuildStep, string|null, int} */
    private static function position(SitemapBuild $build): array
    {
        return [$build->step, $build->entryKey, $build->cursor];
    }

    /**
     * Start applying once every entry is rendered.
     *
     * @return array{BuildStep, string|null, int}
     */
    private function finishRender(Connection $connection, SitemapBuild $build): array
    {
        if ($this->builds->unrenderedEntries($connection) !== []) {
            return [BuildStep::Render, null, 0];
        }

        return $this->following($connection, $build, BuildStep::Render, null);
    }

    private function delete(Connection $connection, SitemapBuild $build): ?int
    {
        $entryKey = (string) $build->entryKey;
        $keys = $this->builds->isWhole($connection, $entryKey)
            ? null
            : fn (int $after): array => $this->builds->keys($connection, $entryKey, $after, 1000);

        return $this->layout->delete($connection, $entryKey, $keys, $build->cursor);
    }

    /**
     * Re-assemble the lowest dirty child sitemap, and upload and store it if it changed. A child sitemap whose
     * recorded usage turns out wrong or too large goes back to placement first.
     *
     * The file is assembled and uploaded between two short transactions, so no database lock waits
     * for the cache: the Assemble step changes no stored URL, so the child sitemap holds still.
     */
    private function assemble(Connection $connection, SitemapBuild $build): ?BuildStep
    {
        $segment = null;
        $step = $this->locked($connection, $build->id, function (SitemapBuild $current) use ($connection, &$segment): array {
            if ($current->step !== BuildStep::Assemble) {
                return self::position($current);
            }

            $dirty = $this->layout->nextDirtySegment($connection);

            if ($dirty === null) {
                return [BuildStep::Publish, null, 0];
            }

            if (! $this->layout->verifyUsage($connection, $dirty, $current->options)) {
                return [BuildStep::Place, null, 0];
            }

            $segment = $dirty;

            return self::position($current);
        });

        if ($segment === null) {
            return $step;
        }

        $stream = $this->layout->assemble($connection, $segment, $build->options);
        $publication = $build->publication ?? PublicationId::forRevision(($build->revision ?? 0) + 1);

        if ($stream !== null && $this->layout->storedHash($connection, $segment) !== $stream->hash()) {
            // Uploaded before the new hash is recorded, so every recorded hash is in the cache.
            try {
                $this->publications->store($publication, $this->layout->assembledFiles($connection, $segment, $stream));
            } catch (Throwable $exception) {
                if ($build->publication === null) {
                    $this->publications->discard($publication);
                }

                throw $exception;
            }
        }

        return $this->locked($connection, $build->id, function (SitemapBuild $current) use ($connection, $segment, $stream, $publication): array {
            if ($current->step !== BuildStep::Assemble) {
                return self::position($current);
            }

            $replaced = $this->layout->storedHash($connection, $segment);

            // Stored before the new hash is recorded, so every recorded hash can be restored.
            if ($stream !== null && $replaced !== null && $replaced !== $stream->hash()) {
                $this->files->store($connection, $stream);
            }

            if ($this->layout->storeSegment($connection, $segment, $stream)) {
                $this->builds->markChanged($connection, $stream === null ? $current->publication : $publication);
                // Kept while the published sitemap still lists it.
                $this->files->forget($connection, $replaced === '' ? [] : [(string) $replaced]);
            }

            return self::position($current);
        });
    }

    /**
     * @param  int|null  $cursor  The position after the batch, or null when the step is done for its entry.
     * @return array{BuildStep, string|null, int}
     */
    private function continued(Connection $connection, SitemapBuild $build, ?int $cursor): array
    {
        return $cursor === null
            ? $this->following($connection, $build, $build->step, $build->entryKey)
            : [$build->step, $build->entryKey, $cursor];
    }

    /**
     * The position after the step is done for the entry: the step for the next entry, or the next
     * step with work.
     *
     * @return array{BuildStep, string|null, int}
     */
    private function following(Connection $connection, SitemapBuild $build, BuildStep $step, ?string $entryKey): array
    {
        $order = [
            BuildStep::Reset->value => $build->relayout ? [null] : [],
            // In configuration order, so the child sitemaps list the entries' URLs in that order.
            BuildStep::Insert->value => $outdated = array_values(array_intersect($build->entryKeys, $this->builds->outdatedEntries($connection))),
            BuildStep::Delete->value => $outdated,
            BuildStep::Remove->value => $build->removedEntryKeys,
            BuildStep::Discard->value => $outdated,
            BuildStep::Place->value => [null],
        ];
        $passed = $step === BuildStep::Render;

        foreach ($order as $candidate => $entryKeys) {
            foreach ($entryKeys as $candidateKey) {
                if ($passed) {
                    return [BuildStep::from($candidate), $candidateKey, 0];
                }

                $passed = $candidate === $step->value && $candidateKey === $entryKey;
            }
        }

        return [BuildStep::Assemble, null, 0];
    }
}
