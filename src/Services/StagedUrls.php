<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Contracts\KeyedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Enums\RenderOutcome;
use SkyRaptor\LaravelSitemap\Support\Deadline;
use Throwable;

/**
 * @internal URLs rendered for the build in progress, kept apart from the published URLs until
 * the build applies them. An outdated entry is split into chunks of models that any number of
 * workers lease and render in parallel; each chunk stages in one transaction, so a render of any
 * size resumes where it stopped and never stages a model twice. Entries that do not list models
 * are one chunk.
 *
 * @phpstan-import-type RenderedUrl from SitemapRenderer
 */
class StagedUrls
{
    private const int CHUNK_SIZE = 1000;

    // A chunk whose worker stopped is leased again after this; above a render job's timeout.
    private const int LEASE_SECONDS = 120;

    private const int WRITE_BATCH_SIZE = 500;

    private const int SPOOL_MEMORY_BYTES = 1_048_576;

    public function __construct(
        private readonly SitemapRenderer $renderer,
        private readonly SitemapBuildStore $builds,
    ) {}

    /**
     * Render chunks of the entry until it is staged, the deadline passes, or every chunk left is
     * leased by another worker. An entry no longer configured stages nothing; the next build
     * removes it.
     *
     * @param  Deadline|null  $deadline  After which no further chunk starts.
     * @param  bool  $takeOver  Lease chunks of other workers too, so the entry is staged without waiting for them.
     * @param  (Closure(): void)|null  $moreWork  Called while chunks are left to reserve, to enlist another worker.
     */
    public function render(
        Connection $connection,
        string $build,
        string $entryKey,
        ?SitemapEntry $entry,
        ?Deadline $deadline,
        bool $takeOver = false,
        ?Closure $moreWork = null,
    ): RenderOutcome {
        do {
            $chunk = $this->reserve($connection, $build, $entryKey, $entry, $takeOver);

            if ($chunk instanceof RenderOutcome) {
                return $chunk;
            }

            if ($moreWork !== null && $chunk[1]) {
                $moreWork();
            }

            try {
                $staging = $this->stage($connection, $build, $chunk[0], $entry);
            } catch (Throwable $exception) {
                $this->builds->expireLease($connection, $chunk[0]);

                throw $exception;
            }

            if (! $staging) {
                return RenderOutcome::Rendered;
            }
        } while ($deadline === null || ! $deadline->passed());

        return RenderOutcome::Paused;
    }

    /**
     * Delete a batch of the entry's staged URLs.
     *
     * @return bool Whether none are left.
     */
    public function discard(Connection $connection, string $entryKey): bool
    {
        $ids = $connection->table('sitemap_staged_urls')->where('entry_key', $entryKey)
            ->orderBy('id')->limit(self::CHUNK_SIZE)->pluck('id')->all();
        $connection->table('sitemap_staged_urls')->whereIn('id', $ids)->delete();

        return count($ids) < self::CHUNK_SIZE;
    }

    /**
     * Lease the entry's next chunk: one whose worker stopped, else a new one after the reserved
     * ones, else, when taking over, one another worker is rendering.
     *
     * @return array{RenderChunk, bool}|RenderOutcome The chunk and whether chunks are left to reserve.
     */
    private function reserve(Connection $connection, string $build, string $entryKey, ?SitemapEntry $entry, bool $takeOver): array|RenderOutcome
    {
        return $connection->transaction(function () use ($connection, $build, $entryKey, $entry, $takeOver): array|RenderOutcome {
            $progress = $this->builds->lock($connection, $build, shared: true) === null
                ? null
                : $this->builds->lockReservations($connection, $entryKey);

            if ($progress === null) {
                return RenderOutcome::Rendered;
            }

            $now = Carbon::now()->getTimestamp();
            $leasedUntil = $now + self::LEASE_SECONDS;
            $chunk = $this->builds->leaseChunkAgain($connection, $entryKey, $progress['whole'], $now, $leasedUntil, takeOver: false);

            if ($chunk === null && ! $progress['reserved']) {
                $untilKey = $this->chunkEnd($connection, $entryKey, $entry, $progress['whole'], $progress['cursor']);
                $chunk = $this->builds->reserveChunk($connection, $entryKey, $progress['whole'], $progress['cursor'], $untilKey, $leasedUntil);

                return [$chunk, $untilKey !== null];
            }

            $chunk ??= $takeOver ? $this->builds->leaseChunkAgain($connection, $entryKey, $progress['whole'], $now, $leasedUntil, takeOver: true) : null;

            if ($chunk !== null) {
                return [$chunk, ! $progress['reserved']];
            }

            // Every chunk is reserved: the entry is rendered once none is left to stage.
            return array_key_exists($entryKey, $this->builds->unrenderedEntries($connection))
                ? RenderOutcome::RenderingElsewhere
                : RenderOutcome::Rendered;
        });
    }

    /**
     * The last key of the entry's next chunk after the cursor, or null when the rest fits in one.
     * Only keys are read, so reserving stays cheap while workers render the chunks.
     */
    private function chunkEnd(Connection $connection, string $entryKey, ?SitemapEntry $entry, bool $whole, ?string $cursor): ?string
    {
        if (! $entry instanceof KeyedSitemapEntry) {
            return null;
        }

        $key = $whole
            ? $entry->itemKeyAfter($cursor, self::CHUNK_SIZE)
            : $this->builds->keyIdAfter($connection, $entryKey, (int) $cursor, self::CHUNK_SIZE);

        return $key === null ? null : (string) $key;
    }

    /**
     * Render the chunk into a spool file, outside any transaction, then stage it in a transaction
     * that completes the chunk. When another worker staged the chunk first, stage nothing.
     *
     * @return bool Whether the build is still in progress.
     */
    private function stage(Connection $connection, string $build, RenderChunk $chunk, ?SitemapEntry $entry): bool
    {
        $spool = fopen('php://temp/maxmemory:'.self::SPOOL_MEMORY_BYTES, 'w+b') ?: throw new RuntimeException('Unable to open a sitemap render spool.');

        try {
            foreach ($this->renderChunk($connection, $chunk, $entry) as $url) {
                fwrite($spool, json_encode($url, JSON_THROW_ON_ERROR)."\n");
            }

            rewind($spool);

            return $connection->transaction(function () use ($connection, $build, $chunk, $spool): bool {
                if ($this->builds->lock($connection, $build, shared: true) === null) {
                    return false;
                }

                if ($this->builds->completeChunk($connection, $chunk)) {
                    $this->insertSpooled($connection, $chunk->entryKey, $spool);
                }

                return true;
            });
        } finally {
            fclose($spool);
        }
    }

    /** @param resource $spool */
    private function insertSpooled(Connection $connection, string $entryKey, mixed $spool): void
    {
        $batch = [];

        while (($line = fgets($spool)) !== false) {
            /** @var RenderedUrl $url */
            $url = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $batch[] = ['entry_key' => $entryKey, ...$url];

            if (count($batch) === self::WRITE_BATCH_SIZE) {
                $connection->table('sitemap_staged_urls')->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $connection->table('sitemap_staged_urls')->insert($batch);
        }
    }

    /**
     * The URLs of the chunk's models, as they render.
     *
     * @return iterable<RenderedUrl>
     */
    private function renderChunk(Connection $connection, RenderChunk $chunk, ?SitemapEntry $entry): iterable
    {
        if ($entry === null) {
            return;
        }

        if (! $entry instanceof KeyedSitemapEntry) {
            $items = $this->renderer->renderItems($entry);
        } elseif ($chunk->whole) {
            $items = $this->renderer->renderItems($entry, null, $chunk->afterKey, $chunk->untilKey);
        } else {
            $keys = $this->builds->keys(
                $connection,
                $chunk->entryKey,
                (int) $chunk->afterKey,
                self::CHUNK_SIZE,
                $chunk->untilKey === null ? null : (int) $chunk->untilKey,
            );
            $items = $this->renderer->renderItems($entry, array_values($keys));
        }

        foreach ($items as $urls) {
            yield from $urls;
        }
    }
}
