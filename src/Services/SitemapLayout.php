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
 * re-assembles only the segments whose rows changed. Every method does one bounded batch, so
 * builds of any size progress in short transactions; segments track their usage as rows move.
 * Each segment belongs to one group of URLs (see SitemapGroup), so a group's URLs fill only its
 * own segments.
 */
class SitemapLayout
{
    /** A URL listed by an earlier row; it becomes listed when that row is removed. */
    private const int DUPLICATE = -1;

    private const int BATCH_SIZE = 1000;

    private const int KEY_BATCH_SIZE = 500;

    private const array DELETED_COLUMNS = ['stored.id', 'stored.item_key', 'stored.url_hash', 'stored.bytes', 'stored.segment', 'stored.file_group'];

    public function __construct(private readonly SitemapRenderer $renderer) {}

    /**
     * Unplace a batch of rows, because the render options changed. The first batch empties every segment.
     *
     * @return int|null The cursor of the next batch, or null when done.
     */
    public function reset(Connection $connection, int $afterId): ?int
    {
        if ($afterId === 0) {
            $connection->table('sitemap_segments')->update(['tags' => 0, 'bytes' => 0, 'dirty' => true]);
        }

        $ids = $connection->table('sitemap_urls')->where('id', '>', $afterId)
            ->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->map(intval(...))->all();
        $connection->table('sitemap_urls')->whereIn('id', $ids)->whereNotNull('segment')->update(['segment' => null]);

        return count($ids) < self::BATCH_SIZE ? null : (int) end($ids);
    }

    /**
     * Store a batch of the entry's staged rows that differ from its stored ones, unplaced.
     *
     * @return int|null The cursor of the next batch, or null when done.
     */
    public function insert(Connection $connection, string $entryKey, int $afterId): ?int
    {
        $ids = $connection->table('sitemap_staged_urls')->where('entry_key', $entryKey)->where('id', '>', $afterId)
            ->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->map(intval(...))->all();

        if ($ids !== []) {
            $connection->table('sitemap_urls')->insertUsing(
                ['entry_key', 'item_key', 'url_hash', 'xml', 'xml_hash', 'bytes', 'file_group'],
                $connection->table('sitemap_staged_urls as staged')
                    ->where('staged.entry_key', $entryKey)
                    ->whereBetween('staged.id', [$ids[0], end($ids)])
                    ->whereNotExists(fn (Builder $query): Builder => $query->from('sitemap_urls as unchanged')
                        ->whereColumn('unchanged.entry_key', 'staged.entry_key')
                        ->whereColumn('unchanged.item_key', 'staged.item_key')
                        ->whereColumn('unchanged.url_hash', 'staged.url_hash')
                        ->whereColumn('unchanged.xml_hash', 'staged.xml_hash')
                        ->whereColumn('unchanged.file_group', 'staged.file_group'))
                    ->orderBy('staged.id')
                    ->select(['staged.entry_key', 'staged.item_key', 'staged.url_hash', 'staged.xml', 'staged.xml_hash', 'staged.bytes', 'staged.file_group']),
            );
        }

        return count($ids) < self::BATCH_SIZE ? null : (int) end($ids);
    }

    /**
     * Delete a batch of the entry's stored rows that its staged rows no longer contain: among
     * all its rows, or only among those of the given models.
     *
     * @param  (callable(int): array<int, string>)|null  $keys  The next model keys after a cursor, by cursor; null for all rows.
     * @return int|null The cursor of the next batch, or null when done.
     */
    public function delete(Connection $connection, string $entryKey, ?callable $keys, int $after): ?int
    {
        $stale = $connection->table('sitemap_urls as stored')
            ->where('stored.entry_key', $entryKey)
            ->whereNotExists(fn (Builder $staged): Builder => $staged->from('sitemap_staged_urls as staged')
                ->whereColumn('staged.entry_key', 'stored.entry_key')
                ->whereColumn('staged.item_key', 'stored.item_key')
                ->whereColumn('staged.url_hash', 'stored.url_hash')
                ->whereColumn('staged.xml_hash', 'stored.xml_hash')
                ->whereColumn('staged.file_group', 'stored.file_group'));

        if ($keys !== null) {
            $batch = $keys($after);

            foreach (array_chunk(array_values($batch), self::KEY_BATCH_SIZE) as $itemKeys) {
                $this->deleteRows($connection, $entryKey, (clone $stale)->whereIn('stored.item_key', $itemKeys)->get(self::DELETED_COLUMNS)->all());
            }

            return $batch === [] ? null : (int) array_key_last($batch);
        }

        $ids = $connection->table('sitemap_urls')->where('entry_key', $entryKey)->where('id', '>', $after)
            ->orderBy('id')->limit(self::BATCH_SIZE)->pluck('id')->map(intval(...))->all();

        if ($ids !== []) {
            $this->deleteRows($connection, $entryKey, $stale->whereBetween('stored.id', [$ids[0], end($ids)])->get(self::DELETED_COLUMNS)->all());
        }

        return count($ids) < self::BATCH_SIZE ? null : (int) end($ids);
    }

    /**
     * Delete a batch of the rows of an entry that is no longer configured.
     *
     * @return bool Whether none are left.
     */
    public function remove(Connection $connection, string $entryKey): bool
    {
        $rows = $connection->table('sitemap_urls as stored')->where('stored.entry_key', $entryKey)
            ->orderBy('stored.id')->limit(self::BATCH_SIZE)->get(self::DELETED_COLUMNS)->all();
        $this->deleteRows($connection, $entryKey, $rows);

        return count($rows) < self::BATCH_SIZE;
    }

    /**
     * Delete the rows. A changed URL hands its segment to the row replacing it in the same group, so
     * changing a URL re-assembles only its own segment; a removed URL, or one moving to another
     * group, lets a duplicate of it be placed again.
     *
     * @param  array<int, stdClass>  $rows  Rows of the entry.
     */
    private function deleteRows(Connection $connection, string $entryKey, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $listed = array_filter($rows, static fn (stdClass $row): bool => $row->segment !== null && (int) $row->segment >= 0);
        $replacements = $this->replacements($connection, $entryKey, $listed);
        $usage = [];
        $handovers = [];
        $removedUrls = [];

        foreach ($listed as $row) {
            $segment = (int) $row->segment;
            $usage[$segment] ??= ['tags' => 0, 'bytes' => 0];
            $usage[$segment]['bytes'] -= (int) $row->bytes;
            $replacement = $replacements[$row->item_key."\0".$row->url_hash] ?? null;
            $replacement = $replacement?->file_group === $row->file_group ? $replacement : null;

            if ($replacement === null) {
                $usage[$segment]['tags']--;
                $removedUrls[] = (string) $row->url_hash;
            } else {
                $usage[$segment]['bytes'] += (int) $replacement->bytes;
                $handovers[$segment][] = (int) $replacement->id;
            }
        }

        foreach (array_chunk(array_map(static fn (stdClass $row): int => (int) $row->id, $rows), self::BATCH_SIZE) as $ids) {
            $connection->table('sitemap_urls')->whereIn('id', $ids)->delete();
        }

        foreach ($handovers as $segment => $ids) {
            $connection->table('sitemap_urls')->whereIn('id', $ids)->update(['segment' => $segment]);
        }

        foreach (array_chunk(array_values(array_unique($removedUrls)), self::BATCH_SIZE) as $urlHashes) {
            $connection->table('sitemap_urls')->where('segment', self::DUPLICATE)->whereIn('url_hash', $urlHashes)
                ->update(['segment' => null]);
        }

        foreach ($usage as $segment => $delta) {
            $connection->table('sitemap_segments')->where('segment', $segment)->incrementEach($delta, ['dirty' => true]);
        }
    }

    /**
     * The unplaced rows that replace the given listed rows: the same URL of the same model.
     *
     * @param  array<int, stdClass>  $listed
     * @return array<string, stdClass> By item key and URL hash.
     */
    private function replacements(Connection $connection, string $entryKey, array $listed): array
    {
        $replacements = [];

        foreach (array_chunk(array_values(array_unique(array_map(static fn (stdClass $row): string => (string) $row->url_hash, $listed))), self::KEY_BATCH_SIZE) as $urlHashes) {
            $rows = $connection->table('sitemap_urls')->where('entry_key', $entryKey)->whereNull('segment')
                ->whereIn('url_hash', $urlHashes)->get(['id', 'item_key', 'url_hash', 'bytes', 'file_group']);

            foreach ($rows as $row) {
                $replacements[$row->item_key."\0".$row->url_hash] = $row;
            }
        }

        return $replacements;
    }

    /**
     * Make room in one overfull segment, or else place a batch of unplaced rows in the first
     * segments of their group with room, in insertion order, opening new segments under the lowest
     * free numbers and parts. A URL listed already becomes a duplicate.
     *
     * @return bool Whether every row is placed.
     */
    public function place(Connection $connection, SitemapRenderOptions $options): bool
    {
        $maxTags = $options->maxTagsPerSitemap;
        $maxBytes = $options->maxBytesPerSitemap - $this->renderer->urlSetBytes($options);
        $usage = [];
        $candidates = [];
        $parts = [];

        foreach ($connection->table('sitemap_segments')->orderBy('segment')->get(['segment', 'tags', 'bytes', 'file_group', 'part']) as $segment) {
            $number = (int) $segment->segment;
            $group = (string) $segment->file_group;
            $usage[$number] = ['tags' => (int) $segment->tags, 'bytes' => (int) $segment->bytes];
            $parts[$group][(int) $segment->part] = true;

            if ($usage[$number]['tags'] > $maxTags || $usage[$number]['bytes'] > $maxBytes) {
                $this->evict($connection, $number, $usage[$number], $maxTags, $maxBytes);

                return false;
            }

            if ($usage[$number]['tags'] < $maxTags && $usage[$number]['bytes'] < $maxBytes) {
                $candidates[$group][] = $number;
            }
        }

        $rows = $connection->table('sitemap_urls')->whereNull('segment')
            ->orderBy('id')->limit(self::BATCH_SIZE)->get(['id', 'url_hash', 'bytes', 'file_group'])->all();

        if ($rows === []) {
            return true;
        }

        $listed = array_fill_keys($connection->table('sitemap_urls')->where('segment', '>=', 0)
            ->whereIn('url_hash', array_map(static fn (stdClass $row): string => (string) $row->url_hash, $rows))
            ->pluck('url_hash')->map(strval(...))->all(), true);
        $nextNumber = 0;
        $placements = [];
        $placed = [];

        foreach ($rows as $row) {
            $urlHash = (string) $row->url_hash;
            $bytes = (int) $row->bytes;
            $group = (string) $row->file_group;

            if ($bytes > $maxBytes) {
                throw new LogicException('A sitemap URL fragment exceeds the configured byte limit.');
            }

            if (isset($listed[$urlHash])) {
                $placements[self::DUPLICATE][] = (int) $row->id;

                continue;
            }

            $listed[$urlHash] = true;

            while (($segment = $candidates[$group][0] ?? null) === null
                || $usage[$segment]['tags'] >= $maxTags
                || $usage[$segment]['bytes'] + $bytes > $maxBytes) {
                if ($segment !== null) {
                    array_shift($candidates[$group]);

                    continue;
                }

                while (isset($usage[$nextNumber])) {
                    $nextNumber++;
                }

                if ($nextNumber >= SitemapRenderOptions::MAX_SITEMAP_ITEMS) {
                    throw new LogicException('A sitemap index cannot contain more than 50000 child sitemaps.');
                }

                $part = 0;

                while (isset($parts[$group][$part])) {
                    $part++;
                }

                $usage[$nextNumber] = ['tags' => 0, 'bytes' => 0];
                $parts[$group][$part] = true;
                $connection->table('sitemap_segments')->insert([
                    'segment' => $nextNumber, 'file_group' => $group, 'part' => $part,
                    'tags' => 0, 'bytes' => 0, 'hash' => '', 'size' => 0, 'dirty' => true,
                ]);
                $candidates[$group] = [$nextNumber];
            }

            $usage[$segment] = [
                'tags' => $usage[$segment]['tags'] + 1,
                'bytes' => $usage[$segment]['bytes'] + $bytes,
            ];
            $placements[$segment][] = (int) $row->id;
            $placed[$segment] = true;
        }

        foreach ($placements as $segment => $ids) {
            $connection->table('sitemap_urls')->whereIn('id', $ids)->update(['segment' => $segment]);
        }

        foreach (array_keys($placed) as $segment) {
            $connection->table('sitemap_segments')->where('segment', $segment)
                ->update([...$usage[$segment], 'dirty' => true]);
        }

        return count($rows) < self::BATCH_SIZE;
    }

    /**
     * A changed URL keeps its segment even when it grew, so move the segment's newest rows back
     * to placement until it fits.
     *
     * @param  array{tags: int, bytes: int}  $used
     */
    private function evict(Connection $connection, int $segment, array $used, int $maxTags, int $maxBytes): void
    {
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

        $connection->table('sitemap_segments')->where('segment', $segment)->update([...$used, 'dirty' => true]);
    }

    /**
     * Correct the recorded usage of the segment from its rows.
     *
     * @return bool Whether the segment fits the limits.
     */
    public function verifyUsage(Connection $connection, int $segment, SitemapRenderOptions $options): bool
    {
        $actual = $connection->table('sitemap_urls')->where('segment', $segment)
            ->selectRaw('count(*) as tags, coalesce(sum(bytes), 0) as bytes')->first();
        $used = ['tags' => (int) ($actual->tags ?? 0), 'bytes' => (int) ($actual->bytes ?? 0)];
        $connection->table('sitemap_segments')->where('segment', $segment)
            ->where(fn (Builder $query): Builder => $query->where('tags', '!=', $used['tags'])->orWhere('bytes', '!=', $used['bytes']))
            ->update($used);

        return $used['tags'] <= $options->maxTagsPerSitemap
            && $used['bytes'] <= $options->maxBytesPerSitemap - $this->renderer->urlSetBytes($options);
    }

    /**
     * Assemble the child sitemaps stored as the given files again, e.g. because the disk lost them.
     *
     * @param  list<string>  $hashes
     */
    public function reassemble(Connection $connection, array $hashes): void
    {
        foreach (array_chunk($hashes, 500) as $batch) {
            $connection->table('sitemap_segments')->whereIn('hash', $batch)->update(['dirty' => true]);
        }
    }

    /** The lowest segment whose rows changed since it was last assembled, if any. */
    public function nextDirtySegment(Connection $connection): ?int
    {
        $segment = $connection->table('sitemap_segments')->useWritePdo()->where('dirty', true)->min('segment');

        return $segment === null ? null : (int) $segment;
    }

    /** The hash of the segment's published file: empty before it was first assembled, null without the segment. */
    public function storedHash(Connection $connection, int $segment): ?string
    {
        $hash = $connection->table('sitemap_segments')->useWritePdo()->where('segment', $segment)->value('hash');

        return $hash === null ? null : (string) $hash;
    }

    /**
     * Assemble the segment from its rows.
     *
     * @return TemporarySitemapStream|null The file, or null when the segment has no rows left.
     */
    public function assemble(Connection $connection, int $segment, SitemapRenderOptions $options): ?TemporarySitemapStream
    {
        $tags = 0;
        $fragments = function () use ($connection, $segment, &$tags): iterable {
            foreach ($this->fragments($connection, $segment) as $fragment) {
                $tags++;

                yield $fragment;
            }
        };
        $stream = $this->renderer->assembleUrlSet($fragments(), $options);

        return $tags === 0 ? null : $stream;
    }

    /**
     * Record the assembled file of the segment, or remove the segment without rows.
     *
     * @return bool Whether the published file changed.
     */
    public function storeSegment(Connection $connection, int $segment, ?TemporarySitemapStream $stream): bool
    {
        $stored = $connection->table('sitemap_segments')->where('segment', $segment)->first(['hash']);

        if ($stored === null) {
            return false;
        }

        if ($stream === null) {
            $connection->table('sitemap_segments')->where('segment', $segment)->delete();

            return (string) $stored->hash !== '';
        }

        $changed = (string) $stored->hash !== $stream->hash();
        $connection->table('sitemap_segments')->where('segment', $segment)->update([
            'dirty' => false,
            ...$changed ? ['hash' => $stream->hash(), 'size' => $stream->size(), 'modified_at' => Carbon::now()->toDateTimeString()] : [],
        ]);

        return $changed;
    }

    /**
     * The files to publish: the index, or the single child sitemap, and every child sitemap by the
     * hash of the file the database holds since the build that last changed it.
     */
    public function files(Connection $connection, SitemapRenderOptions $options): SitemapFiles
    {
        $segments = $connection->table('sitemap_segments')->orderBy('file_group')->orderBy('part')
            ->get(['file_group', 'part', 'hash', 'size', 'modified_at']);
        $files = new SitemapFiles;

        if ($segments->isEmpty()) {
            $files->add('sitemap.xml', $this->renderer->assembleUrlSet([], $options));

            return $files;
        }

        // Grouped URLs always get an index, so their group's file names stay stable.
        $single = $segments->count() === 1 && (string) $segments->first()->file_group === '';
        $index = [];

        foreach ($segments as $segment) {
            $group = (string) $segment->file_group;
            $part = (int) $segment->part;
            $name = $single ? 'sitemap.xml' : SitemapGroup::fileName($group, $part);
            $files->expect($name, (string) $segment->hash, (int) $segment->size);
            $index[] = ['url' => $options->fileUrl($group, $part), 'lastModified' => Carbon::parse((string) $segment->modified_at)];
        }

        if (! $single) {
            $files->add('sitemap.xml', $this->renderer->assembleIndex($index, $options));
        }

        return $files;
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
