<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use SkyRaptor\LaravelSitemap\Enums\BuildStep;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use stdClass;

/**
 * @internal Persists the build in progress. At most one exists; every step locks its row, so steps
 * of the same build never overlap, even when two processes resume it at once.
 */
class SitemapBuildStore
{
    private const int ID = 1;

    private const int WRITE_BATCH_SIZE = 500;

    public function __construct(private readonly DatabaseManager $database) {}

    public function current(): ?SitemapBuild
    {
        $row = $this->database->connection()->table('sitemap_builds')->useWritePdo()->find(self::ID);

        return $row instanceof stdClass ? SitemapBuild::fromRow($row) : null;
    }

    /**
     * Lock the build within the caller's transaction; null when it is no longer in progress. A
     * shared lock lets renders run in parallel while keeping steps from advancing the build.
     */
    public function lock(Connection $connection, string $build, bool $shared = false): ?SitemapBuild
    {
        $query = $connection->table('sitemap_builds')->useWritePdo()->where('id', self::ID)->where('build', $build);
        $row = ($shared ? $query->sharedLock() : $query->lockForUpdate())->first();

        return $row instanceof stdClass ? SitemapBuild::fromRow($row) : null;
    }

    /**
     * Start a build of the given plan unless another one started first.
     *
     * @param  non-empty-list<string>  $entryKeys
     * @param  list<string>  $removedEntryKeys
     * @param  array<string, RenderScope>  $pending  What to render of each outdated entry.
     * @param  array<string, string>  $fingerprints  Of the entries rendered as a whole, by key.
     */
    public function start(
        Connection $connection,
        string $capture,
        ?int $revision,
        array $entryKeys,
        SitemapRenderOptions $options,
        array $removedEntryKeys,
        bool $relayout,
        ?string $changeMarker,
        array $pending,
        array $fingerprints,
    ): ?SitemapBuild {
        return $connection->transaction(function () use ($connection, $capture, $revision, $entryKeys, $options, $removedEntryKeys, $relayout, $changeMarker, $pending, $fingerprints): ?SitemapBuild {
            $snapshot = SitemapSnapshot::row($entryKeys, $options, 0);
            $started = $connection->table('sitemap_builds')->insertOrIgnore([
                'id' => self::ID,
                'build' => bin2hex(random_bytes(16)),
                'capture' => $capture,
                'revision' => $revision,
                'entry_keys' => $snapshot['entry_keys'],
                'render_options' => $snapshot['render_options'],
                'removed_entry_keys' => json_encode($removedEntryKeys, JSON_THROW_ON_ERROR),
                'relayout' => $relayout,
                'change_marker' => $changeMarker,
                'step' => BuildStep::Render->value,
            ]);

            if ($started !== 1) {
                return null;
            }

            foreach ($pending as $entryKey => $scope) {
                $connection->table('sitemap_build_entries')->insert([
                    'entry_key' => $entryKey,
                    'whole' => $scope->isWhole(),
                    'fingerprint' => $scope->isWhole() ? ($fingerprints[$entryKey] ?? null) : null,
                ]);

                foreach (array_chunk($scope->keys ?? [], self::WRITE_BATCH_SIZE) as $keys) {
                    $connection->table('sitemap_build_keys')->insert(array_map(
                        static fn (string $key): array => ['entry_key' => $entryKey, 'item_key' => $key],
                        $keys,
                    ));
                }
            }

            $row = $connection->table('sitemap_builds')->useWritePdo()->find(self::ID);

            return $row instanceof stdClass ? SitemapBuild::fromRow($row) : null;
        });
    }

    /** Record the next position of the locked build. */
    public function advance(Connection $connection, BuildStep $step, ?string $entryKey = null, int $cursor = 0): void
    {
        $connection->table('sitemap_builds')->where('id', self::ID)
            ->update(['step' => $step->value, 'entry_key' => $entryKey, 'cursor' => $cursor]);
    }

    /** Record that a child sitemap changed, and the publication holding the files assembled so far. */
    public function markChanged(Connection $connection, ?PublicationId $publication): void
    {
        $connection->table('sitemap_builds')->where('id', self::ID)
            ->update(['changed' => true, 'publication' => $publication?->value]);
    }

    /**
     * The fingerprint each entry was last rendered as a whole with.
     *
     * @return array<string, string>
     */
    public function fingerprints(Connection $connection): array
    {
        return $connection->table('sitemap_entry_fingerprints')->useWritePdo()->pluck('fingerprint', 'entry_key')
            ->map(strval(...))->all();
    }

    /**
     * Remove the locked build once it published, keeping the fingerprints of the entries it
     * rendered as a whole and dropping those of entries no longer configured.
     *
     * @param  list<string>  $removedEntryKeys
     */
    public function finish(Connection $connection, array $removedEntryKeys = []): void
    {
        $rendered = $connection->table('sitemap_build_entries')->whereNotNull('fingerprint')->get(['entry_key', 'fingerprint'])
            ->map(static fn (stdClass $row): array => ['entry_key' => (string) $row->entry_key, 'fingerprint' => (string) $row->fingerprint])
            ->all();

        if ($rendered !== []) {
            $connection->table('sitemap_entry_fingerprints')->upsert($rendered, ['entry_key'], ['fingerprint']);
        }

        foreach (array_chunk($removedEntryKeys, self::WRITE_BATCH_SIZE) as $keys) {
            $connection->table('sitemap_entry_fingerprints')->whereIn('entry_key', $keys)->delete();
        }

        $connection->table('sitemap_build_chunks')->delete();
        $connection->table('sitemap_build_keys')->delete();
        $connection->table('sitemap_build_entries')->delete();
        $connection->table('sitemap_builds')->where('id', self::ID)->delete();
    }

    /**
     * Entries not rendered yet: with chunks left to reserve or to stage.
     *
     * @return array<string, bool> Whether each renders as a whole, by key.
     */
    public function unrenderedEntries(?Connection $connection = null): array
    {
        return ($connection ?? $this->database->connection())->table('sitemap_build_entries')->useWritePdo()
            ->where(static fn (QueryBuilder $query): QueryBuilder => $query->where('reserved', false)->orWhereExists(
                static fn (QueryBuilder $chunks): QueryBuilder => $chunks->from('sitemap_build_chunks')
                    ->whereColumn('sitemap_build_chunks.entry_key', 'sitemap_build_entries.entry_key'),
            ))
            ->orderBy('entry_key')->pluck('whole', 'entry_key')
            ->map(static fn (mixed $whole): bool => (bool) $whole)->all();
    }

    /** Whether the build renders the entry as a whole, rather than some of its models. */
    public function isWhole(Connection $connection, string $entryKey): bool
    {
        return (bool) $connection->table('sitemap_build_entries')->where('entry_key', $entryKey)->value('whole');
    }

    /** @return list<string> Every outdated entry, in the order the build applies them. */
    public function outdatedEntries(Connection $connection): array
    {
        return array_values(array_map(strval(...), $connection->table('sitemap_build_entries')->orderBy('entry_key')->pluck('entry_key')->all()));
    }

    /**
     * How far the entry is split into chunks, locked within the caller's transaction, so one
     * process at a time reserves the entry's next chunk.
     *
     * @return array{whole: bool, cursor: string|null, reserved: bool}|null
     */
    public function lockReservations(Connection $connection, string $entryKey): ?array
    {
        $row = $connection->table('sitemap_build_entries')->useWritePdo()->where('entry_key', $entryKey)->lockForUpdate()->first();

        return $row === null ? null : [
            'whole' => (bool) $row->whole,
            'cursor' => $row->cursor === null ? null : (string) $row->cursor,
            'reserved' => (bool) $row->reserved,
        ];
    }

    /**
     * Lease the entry's next chunk up to the until key, or the rest of it when that is null.
     * Hold the entry's reservation lock.
     */
    public function reserveChunk(Connection $connection, string $entryKey, bool $whole, ?string $afterKey, ?string $untilKey, int $leasedUntil): RenderChunk
    {
        $id = $connection->table('sitemap_build_chunks')->insertGetId([
            'entry_key' => $entryKey,
            'after_key' => $afterKey,
            'until_key' => $untilKey,
            'leased_until' => $leasedUntil,
        ]);
        $connection->table('sitemap_build_entries')->where('entry_key', $entryKey)
            ->update(['cursor' => $untilKey, 'reserved' => $untilKey === null]);

        return new RenderChunk((int) $id, $entryKey, $whole, $afterKey, $untilKey);
    }

    /**
     * Lease a chunk of the entry again whose worker presumably stopped: one whose lease lapsed, or
     * any when taking over. Hold the entry's reservation lock.
     */
    public function leaseChunkAgain(Connection $connection, string $entryKey, bool $whole, int $now, int $leasedUntil, bool $takeOver): ?RenderChunk
    {
        $row = $connection->table('sitemap_build_chunks')->useWritePdo()->where('entry_key', $entryKey)
            ->when(! $takeOver, static fn (QueryBuilder $query): QueryBuilder => $query->where('leased_until', '<', $now))
            ->orderBy('leased_until')->first();

        if ($row === null) {
            return null;
        }

        $connection->table('sitemap_build_chunks')->where('id', $row->id)->update(['leased_until' => $leasedUntil]);

        return new RenderChunk(
            (int) $row->id,
            $entryKey,
            $whole,
            $row->after_key === null ? null : (string) $row->after_key,
            $row->until_key === null ? null : (string) $row->until_key,
        );
    }

    /** Let any worker lease the chunk again right away, e.g. after rendering it failed. */
    public function expireLease(Connection $connection, RenderChunk $chunk): void
    {
        $connection->table('sitemap_build_chunks')->where('id', $chunk->id)->update(['leased_until' => 0]);
    }

    /**
     * Remove the chunk once staged, within the caller's transaction.
     *
     * @return bool Whether it was still left, or another worker staged it first.
     */
    public function completeChunk(Connection $connection, RenderChunk $chunk): bool
    {
        return $connection->table('sitemap_build_chunks')->where('id', $chunk->id)->delete() === 1;
    }

    /**
     * The ID of the entry's model key to re-render at the given position after the given ID.
     *
     * @param  positive-int  $position
     */
    public function keyIdAfter(Connection $connection, string $entryKey, int $afterId, int $position): ?int
    {
        $id = $connection->table('sitemap_build_keys')->useWritePdo()
            ->where('entry_key', $entryKey)->where('id', '>', $afterId)
            ->orderBy('id')->offset($position - 1)->limit(1)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * The next models of the entry to re-render.
     *
     * @return array<int, string> Item keys by row ID.
     */
    public function keys(Connection $connection, string $entryKey, int $afterId, int $limit, ?int $untilId = null): array
    {
        return $connection->table('sitemap_build_keys')->useWritePdo()
            ->where('entry_key', $entryKey)->where('id', '>', $afterId)
            ->when($untilId !== null, static fn (QueryBuilder $query): QueryBuilder => $query->where('id', '<=', $untilId))
            ->orderBy('id')->limit($limit)->pluck('item_key', 'id')
            ->map(strval(...))->all();
    }
}
