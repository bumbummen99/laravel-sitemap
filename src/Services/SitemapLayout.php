<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use LogicException;
use stdClass;

/**
 * @internal Stores one row per published URL and lays the rows out in child sitemaps ("segments")
 * that keep their URLs across builds. A build replaces only the rows of what it rendered, and
 * re-assembles only the segments whose rows changed.
 */
class SitemapLayout
{
    /** A URL listed by an earlier row; it becomes listed when that row is removed. */
    private const int DUPLICATE = -1;

    private const int BATCH_SIZE = 1000;

    private const int KEY_BATCH_SIZE = 500;

    public function __construct(private readonly SitemapRenderer $renderer) {}

    /**
     * Apply the batch's staged renders and remove the rows of removed entries, within the build's
     * commit transaction. A URL is listed once, by the first row placed for it.
     *
     * @param  list<string>  $removedEntryKeys
     * @return array<int, TemporarySitemapStream|null> The segments whose content changed, by number; null when removed.
     */
    public function apply(
        Connection $connection,
        StagedUrls $staged,
        string $capture,
        array $removedEntryKeys,
        SitemapRenderOptions $options,
        bool $relayout,
    ): array {
        $dirty = $relayout ? $this->resetPlacement($connection) : [];

        foreach ($staged->scopes($connection, $capture) as $entryKey => $staging) {
            $this->insertChangedRows($connection, $entryKey, $staging['stage']);
            $dirty += $this->deleteStaleRows($connection, $entryKey, $staging['stage'], $staging['scope']);
        }

        foreach ($removedEntryKeys as $entryKey) {
            $dirty += $this->deleteStaleRows($connection, $entryKey, null, RenderScope::whole());
        }

        $limit = $options->maxBytesPerSitemap - $this->renderer->urlSetBytes($options);
        $usage = $this->usage($connection, array_keys($dirty));
        $this->evictOverflow($connection, $usage, $options->maxTagsPerSitemap, $limit);
        $dirty += $this->placePendingRows($connection, $usage, $options->maxTagsPerSitemap, $limit);
        ksort($dirty);

        return $this->reassemble($connection, array_keys($dirty), $options);
    }

    /**
     * The published files: the changed segments as given, the others as expected hashes, which
     * the cache already holds from the build that last changed them.
     *
     * @param  array<int, TemporarySitemapStream|null>  $changed
     */
    public function files(Connection $connection, SitemapRenderOptions $options, array $changed = []): SitemapFiles
    {
        $segments = $connection->table('sitemap_segments')->orderBy('segment')->get(['segment', 'hash', 'size', 'modified_at']);
        $files = new SitemapFiles;

        if ($segments->isEmpty()) {
            $files->add('sitemap.xml', $this->renderer->assembleUrlSet([], $options));

            return $files;
        }

        $single = $segments->count() === 1;
        $modifiedAt = [];

        foreach ($segments as $segment) {
            $number = (int) $segment->segment;
            $name = $single ? 'sitemap.xml' : "sitemap_{$number}.xml";
            $stream = $changed[$number] ?? null;
            $stream === null
                ? $files->expect($name, (string) $segment->hash, (int) $segment->size)
                : $files->add($name, $stream);
            $modifiedAt[$number] = Carbon::parse((string) $segment->modified_at);
        }

        if (! $single) {
            $files->add('sitemap.xml', $this->renderer->assembleIndex($modifiedAt, $options));
        }

        return $files;
    }

    /** Every published file, assembled from the stored rows, e.g. to restore a lost cache. */
    public function restore(Connection $connection, SitemapRenderOptions $options): SitemapFiles
    {
        $streams = [];

        foreach ($connection->table('sitemap_segments')->orderBy('segment')->pluck('segment') as $segment) {
            $streams[(int) $segment] = $this->renderer->assembleUrlSet($this->fragments($connection, (int) $segment), $options);
        }

        return $this->files($connection, $options, $streams);
    }

    /** @return array<int, true> */
    private function resetPlacement(Connection $connection): array
    {
        $segments = $connection->table('sitemap_segments')->pluck('segment')->all();
        $connection->table('sitemap_urls')->whereNotNull('segment')->update(['segment' => null]);

        return array_fill_keys(array_map(intval(...), $segments), true);
    }

    /**
     * Insert the staged rows that differ from the stored ones. A changed URL keeps the segment of
     * the row it replaces, so changing a URL re-assembles only its own segment.
     */
    private function insertChangedRows(Connection $connection, string $entryKey, string $stage): void
    {
        $changed = $connection->table('sitemap_staged_urls as staged')
            ->where('staged.stage', $stage)
            ->whereNotExists(fn (Builder $query): Builder => $query->from('sitemap_urls as unchanged')
                ->where('unchanged.entry_key', $entryKey)
                ->whereColumn('unchanged.item_key', 'staged.item_key')
                ->whereColumn('unchanged.url_hash', 'staged.url_hash')
                ->whereColumn('unchanged.xml_hash', 'staged.xml_hash'))
            ->selectRaw('? as entry_key', [$entryKey])
            ->addSelect(['staged.item_key', 'staged.url_hash', 'staged.xml', 'staged.xml_hash', 'staged.bytes'])
            ->selectSub(fn (Builder $query): Builder => $query->from('sitemap_urls as replaced')
                ->selectRaw('max(replaced.segment)')
                ->where('replaced.entry_key', $entryKey)
                ->whereColumn('replaced.item_key', 'staged.item_key')
                ->whereColumn('replaced.url_hash', 'staged.url_hash')
                ->where('replaced.segment', '>=', 0), 'segment')
            ->orderBy('staged.id');

        $connection->table('sitemap_urls')->insertUsing(
            ['entry_key', 'item_key', 'url_hash', 'xml', 'xml_hash', 'bytes', 'segment'],
            $changed,
        );
    }

    /**
     * Delete the scope's stored rows that the staged rows no longer contain, or all of them
     * without a stage. Duplicates of a deleted listed URL are placed again.
     *
     * @return array<int, true> The segments that lost rows.
     */
    private function deleteStaleRows(Connection $connection, string $entryKey, ?string $stage, RenderScope $scope): array
    {
        $stale = function (?array $keys, int $afterId) use ($connection, $entryKey, $stage): Builder {
            $query = $connection->table('sitemap_urls as stored')
                ->where('stored.entry_key', $entryKey)
                ->select(['stored.id', 'stored.url_hash', 'stored.segment']);

            if ($stage !== null) {
                $query->whereNotExists(fn (Builder $staged): Builder => $staged->from('sitemap_staged_urls as staged')
                    ->where('staged.stage', $stage)
                    ->whereColumn('staged.item_key', 'stored.item_key')
                    ->whereColumn('staged.url_hash', 'stored.url_hash')
                    ->whereColumn('staged.xml_hash', 'stored.xml_hash'));
            }

            return $keys === null
                ? $query->where('stored.id', '>', $afterId)->orderBy('stored.id')->limit(self::BATCH_SIZE)
                : $query->whereIn('stored.item_key', $keys);
        };

        $dirty = [];

        if ($scope->keys !== null) {
            foreach (array_chunk($scope->keys, self::KEY_BATCH_SIZE) as $keys) {
                $dirty += $this->deleteRows($connection, $stale($keys, 0)->get()->all());
            }

            return $dirty;
        }

        $afterId = 0;

        do {
            $rows = $stale(null, $afterId)->get()->all();
            $dirty += $this->deleteRows($connection, $rows);
            $afterId = $rows === [] ? $afterId : (int) end($rows)->id;
        } while (count($rows) === self::BATCH_SIZE);

        return $dirty;
    }

    /**
     * @param  array<int, stdClass>  $rows
     * @return array<int, true>
     */
    private function deleteRows(Connection $connection, array $rows): array
    {
        $dirty = [];
        $listedUrls = [];

        foreach ($rows as $row) {
            if ($row->segment !== null && (int) $row->segment >= 0) {
                $dirty[(int) $row->segment] = true;
                $listedUrls[] = (string) $row->url_hash;
            }
        }

        foreach (array_chunk(array_map(static fn (stdClass $row): int => (int) $row->id, $rows), self::BATCH_SIZE) as $ids) {
            $connection->table('sitemap_urls')->whereIn('id', $ids)->delete();
        }

        foreach (array_chunk(array_values(array_unique($listedUrls)), self::BATCH_SIZE) as $urlHashes) {
            $connection->table('sitemap_urls')->where('segment', self::DUPLICATE)->whereIn('url_hash', $urlHashes)
                ->update(['segment' => null]);
        }

        return $dirty;
    }

    /**
     * The URLs and bytes of every segment: stored for untouched ones, counted for the given ones.
     *
     * @param  list<int>  $counted
     * @return array<int, array{tags: int, bytes: int}>
     */
    private function usage(Connection $connection, array $counted): array
    {
        $usage = [];

        foreach ($connection->table('sitemap_segments')->get(['segment', 'tags', 'bytes']) as $segment) {
            $usage[(int) $segment->segment] = ['tags' => (int) $segment->tags, 'bytes' => (int) $segment->bytes];
        }

        foreach (array_chunk($counted, self::KEY_BATCH_SIZE) as $segments) {
            foreach ($segments as $segment) {
                $usage[$segment] = ['tags' => 0, 'bytes' => 0];
            }

            $counts = $connection->table('sitemap_urls')->whereIn('segment', $segments)->groupBy('segment')
                ->select('segment')->selectRaw('count(*) as tags, sum(bytes) as bytes')->get();

            foreach ($counts as $count) {
                $usage[(int) $count->segment] = ['tags' => (int) $count->tags, 'bytes' => (int) $count->bytes];
            }
        }

        return $usage;
    }

    /**
     * A changed URL keeps its segment even when it grew, so move the newest rows of overfull
     * segments back to placement.
     *
     * @param  array<int, array{tags: int, bytes: int}>  $usage
     */
    private function evictOverflow(Connection $connection, array &$usage, int $maxTags, int $maxBytes): void
    {
        foreach ($usage as $segment => $used) {
            if ($used['tags'] <= $maxTags && $used['bytes'] <= $maxBytes) {
                continue;
            }

            $evicted = [];
            $beforeId = PHP_INT_MAX;

            while ($used['tags'] > $maxTags || $used['bytes'] > $maxBytes) {
                $rows = $connection->table('sitemap_urls')->where('segment', $segment)->where('id', '<', $beforeId)
                    ->orderByDesc('id')->limit(self::BATCH_SIZE)->get(['id', 'bytes'])->all();

                if ($rows === []) {
                    throw new LogicException('The usage of a sitemap segment does not match its URLs.');
                }

                foreach ($rows as $row) {
                    if ($used['tags'] <= $maxTags && $used['bytes'] <= $maxBytes) {
                        break;
                    }

                    $evicted[] = (int) $row->id;
                    $used['tags']--;
                    $used['bytes'] -= (int) $row->bytes;
                    $beforeId = (int) $row->id;
                }
            }

            foreach (array_chunk($evicted, self::BATCH_SIZE) as $ids) {
                $connection->table('sitemap_urls')->whereIn('id', $ids)->update(['segment' => null]);
            }

            $usage[$segment] = $used;
        }
    }

    /**
     * Place unplaced rows in the first segments with room, in insertion order, opening new
     * segments under the lowest free numbers. A URL listed already becomes a duplicate.
     *
     * @param  array<int, array{tags: int, bytes: int}>  $usage
     * @return array<int, true> The segments that gained rows.
     */
    private function placePendingRows(Connection $connection, array $usage, int $maxTags, int $maxBytes): array
    {
        ksort($usage);
        $candidates = array_keys(array_filter($usage, static fn (array $used): bool => $used['tags'] < $maxTags && $used['bytes'] < $maxBytes));
        $nextNumber = 0;
        $dirty = [];
        $afterId = 0;

        do {
            $rows = $connection->table('sitemap_urls')->whereNull('segment')->where('id', '>', $afterId)
                ->orderBy('id')->limit(self::BATCH_SIZE)->get(['id', 'url_hash', 'bytes'])->all();

            if ($rows === []) {
                break;
            }

            $listed = array_fill_keys($connection->table('sitemap_urls')->where('segment', '>=', 0)
                ->whereIn('url_hash', array_map(static fn (object $row): string => (string) $row->url_hash, $rows))
                ->pluck('url_hash')->map(strval(...))->all(), true);
            $placements = [];

            foreach ($rows as $row) {
                $urlHash = (string) $row->url_hash;
                $bytes = (int) $row->bytes;

                if ($bytes > $maxBytes) {
                    throw new LogicException('A sitemap URL fragment exceeds the configured byte limit.');
                }

                if (isset($listed[$urlHash])) {
                    $placements[self::DUPLICATE][] = (int) $row->id;

                    continue;
                }

                $listed[$urlHash] = true;

                while (($segment = $candidates[0] ?? null) === null
                    || $usage[$segment]['tags'] >= $maxTags
                    || $usage[$segment]['bytes'] + $bytes > $maxBytes) {
                    if ($segment !== null) {
                        array_shift($candidates);

                        continue;
                    }

                    while (isset($usage[$nextNumber])) {
                        $nextNumber++;
                    }

                    if ($nextNumber >= SitemapRenderOptions::MAX_SITEMAP_ITEMS) {
                        throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
                    }

                    $usage[$nextNumber] = ['tags' => 0, 'bytes' => 0];
                    $candidates = [$nextNumber];
                }

                $usage[$segment]['tags']++;
                $usage[$segment]['bytes'] += $bytes;
                $placements[$segment][] = (int) $row->id;
                $dirty[$segment] = true;
            }

            foreach ($placements as $segment => $ids) {
                $connection->table('sitemap_urls')->whereIn('id', $ids)->update(['segment' => $segment]);
            }

            $afterId = (int) end($rows)->id;
        } while (count($rows) === self::BATCH_SIZE);

        return $dirty;
    }

    /**
     * Re-assemble the segments and store those whose content changed.
     *
     * @param  list<int>  $segments
     * @return array<int, TemporarySitemapStream|null>
     */
    private function reassemble(Connection $connection, array $segments, SitemapRenderOptions $options): array
    {
        $stored = [];
        $changed = [];

        foreach (array_chunk($segments, self::KEY_BATCH_SIZE) as $batch) {
            foreach ($connection->table('sitemap_segments')->whereIn('segment', $batch)->get(['segment', 'hash']) as $segment) {
                $stored[(int) $segment->segment] = (string) $segment->hash;
            }
        }

        foreach ($segments as $segment) {
            $tags = 0;
            $bytes = 0;
            $fragments = function () use ($connection, $segment, &$tags, &$bytes): iterable {
                foreach ($this->fragments($connection, $segment) as $fragment) {
                    $tags++;
                    $bytes += strlen($fragment);

                    yield $fragment;
                }
            };
            $stream = $this->renderer->assembleUrlSet($fragments(), $options);

            if ($tags === 0) {
                if (isset($stored[$segment])) {
                    $connection->table('sitemap_segments')->where('segment', $segment)->delete();
                    $changed[$segment] = null;
                }

                continue;
            }

            if (($stored[$segment] ?? null) === $stream->hash()) {
                continue;
            }

            $connection->table('sitemap_segments')->upsert([[
                'segment' => $segment,
                'tags' => $tags,
                'bytes' => $bytes,
                'hash' => $stream->hash(),
                'size' => $stream->size(),
                'modified_at' => Carbon::now()->toDateTimeString(),
            ]], ['segment'], ['tags', 'bytes', 'hash', 'size', 'modified_at']);
            $changed[$segment] = $stream;
        }

        return $changed;
    }

    /** @return iterable<string> */
    private function fragments(Connection $connection, int $segment): iterable
    {
        $afterId = 0;

        do {
            $rows = $connection->table('sitemap_urls')->where('segment', $segment)->where('id', '>', $afterId)
                ->orderBy('id')->limit(self::BATCH_SIZE)->get(['id', 'xml'])->all();

            foreach ($rows as $row) {
                yield (string) $row->xml;
            }

            $afterId = $rows === [] ? $afterId : (int) end($rows)->id;
        } while (count($rows) === self::BATCH_SIZE);
    }
}
