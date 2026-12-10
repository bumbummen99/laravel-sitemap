<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Generator;
use Illuminate\Database\Connection;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Contracts\KeyedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;

/**
 * @internal URLs rendered for the build in progress, kept apart from the published URLs until
 * the build applies them. Entries that list models render in chunks that each commit with their
 * progress, so a render of any size resumes where it stopped and never stages a model twice.
 * Other entries stage in one transaction.
 *
 * @phpstan-import-type RenderedUrl from SitemapRenderer
 */
class StagedUrls
{
    private const int CHUNK_SIZE = 1000;

    private const int WRITE_BATCH_SIZE = 500;

    private const int SPOOL_MEMORY_BYTES = 1_048_576;

    public function __construct(
        private readonly SitemapRenderer $renderer,
        private readonly SitemapBuildStore $builds,
    ) {}

    /**
     * Render the entry's outstanding chunks until it is staged or the deadline passes. An entry no
     * longer configured stages nothing more; the next build removes it.
     *
     * @param  float|null  $deadline  A microtime() after which no further chunk starts.
     * @return bool Whether the entry is staged.
     */
    public function render(Connection $connection, string $build, string $entryKey, ?SitemapEntry $entry, ?float $deadline): bool
    {
        while (($staged = $this->stage($connection, $build, $entryKey, $entry)) === false) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                return false;
            }
        }

        return $staged === true;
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
     * Render the entry's next chunk into a spool file, outside any transaction, then store it with
     * its progress in a transaction that holds the entry's row lock. When another process staged
     * the chunk first, store nothing: the caller continues from the recorded progress.
     *
     * @return bool|null True when the entry is staged, false when chunks are left, or null when the
     *                   build is no longer in progress.
     */
    private function stage(Connection $connection, string $build, string $entryKey, ?SitemapEntry $entry): ?bool
    {
        $progress = $this->builds->renderProgress($connection, $entryKey);

        if ($progress === null || $progress['rendered']) {
            return $progress === null ? null : true;
        }

        $spool = fopen('php://temp/maxmemory:'.self::SPOOL_MEMORY_BYTES, 'w+b') ?: throw new RuntimeException('Unable to open a sitemap render spool.');

        try {
            $urls = $this->renderChunk($connection, $entryKey, $entry, $progress['whole'], $progress['cursor']);

            foreach ($urls as $url) {
                fwrite($spool, json_encode($url, JSON_THROW_ON_ERROR)."\n");
            }

            [$cursor, $rendered] = $urls->getReturn();
            rewind($spool);

            return $connection->transaction(function () use ($connection, $build, $entryKey, $progress, $spool, $cursor, $rendered): ?bool {
                if ($this->builds->lock($connection, $build, shared: true) === null) {
                    return null;
                }

                $locked = $this->builds->renderProgress($connection, $entryKey, lock: true);

                if ($locked === null) {
                    return null;
                }

                if ($locked['rendered'] || $locked['cursor'] !== $progress['cursor']) {
                    return $locked['rendered'];
                }

                $this->insertSpooled($connection, $entryKey, $spool);
                $this->builds->saveRenderProgress($connection, $entryKey, $cursor, $rendered);

                return $rendered;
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
     * The URLs of the entry's next chunk, as they render.
     *
     * @return Generator<int, RenderedUrl, mixed, array{string|null, bool}> Returns the progress after the chunk and whether it was the last.
     */
    private function renderChunk(Connection $connection, string $entryKey, ?SitemapEntry $entry, bool $whole, ?string $cursor): Generator
    {
        if ($entry === null) {
            return [$cursor, true];
        }

        if (! $entry instanceof KeyedSitemapEntry) {
            foreach ($this->renderer->renderItems($entry) as $urls) {
                yield from $urls;
            }

            return [null, true];
        }

        if (! $whole) {
            $keys = $this->builds->keys($connection, $entryKey, (int) $cursor, self::CHUNK_SIZE);

            foreach ($this->renderer->renderItems($entry, array_values($keys)) as $urls) {
                yield from $urls;
            }

            return [$keys === [] ? $cursor : (string) array_key_last($keys), count($keys) < self::CHUNK_SIZE];
        }

        $items = 0;

        foreach ($this->renderer->renderItems($entry, null, $cursor) as $key => $urls) {
            yield from $urls;
            $cursor = $key;

            if (++$items === self::CHUNK_SIZE) {
                break;
            }
        }

        return [$cursor, $items < self::CHUNK_SIZE];
    }
}
