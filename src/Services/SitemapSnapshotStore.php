<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;

/** @phpstan-import-type EntryResultRow from SitemapEntryResult */
class SitemapSnapshotStore
{
    private const int RESULT_WRITE_BATCH_SIZE = 50;

    private const int RESULT_DELETE_BATCH_SIZE = 500;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly SitemapRenderer $renderer,
    ) {}

    /** The full-rebuild revision the published entries were rendered for. */
    public function publishedFullVersion(): int
    {
        return (int) (SitemapSnapshot::query()->useWritePdo()->whereKey(SitemapSnapshot::ID)->value('full_version') ?? 0);
    }

    /** The revision of the published snapshot, or null before the first build. */
    public function publishedRevision(?Connection $connection = null): ?int
    {
        $revision = SitemapSnapshot::on($connection?->getNameWithReadWriteType())
            ->useWritePdo()->whereKey(SitemapSnapshot::ID)->value('revision');

        return $revision === null ? null : (int) $revision;
    }

    /**
     * @return array{revision: int, files: SitemapFiles}|null The published revision and its
     *                                                        XML files, or null before the first build.
     */
    public function restorePublishedFiles(): ?array
    {
        $connection = $this->database->connection();

        $published = $connection->transaction(function () use ($connection): ?array {
            $snapshot = $this->lockSnapshot($connection);

            return $snapshot === null ? null : [
                'revision' => $snapshot->revision,
                'entries' => SitemapEntryResult::renderedInOrder($snapshot->entryKeys(), $connection->getNameWithReadWriteType()),
                'options' => $snapshot->renderOptions(),
            ];
        });

        return $published === null ? null : [
            'revision' => $published['revision'],
            'files' => $this->renderer->assemble($published['entries'], $published['options']),
        ];
    }

    /**
     * Run the callback while the snapshot is locked at the given revision, so no build can commit
     * in the meantime. Builds hold the same lock while they publish.
     *
     * @param  Closure(): bool  $callback
     */
    public function whileRevisionIsCurrent(int $revision, Closure $callback): bool
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Publish the sitemap outside a database transaction.');
        }

        return $connection->transaction(
            fn (): bool => $this->lockSnapshot($connection)?->revision === $revision && $callback(),
        );
    }

    /**
     * Load staged results that belong to this exact set of captured changes.
     *
     * @param  list<string>  $entryKeys
     * @return list<EntryResultRow>
     */
    public function candidateResultsFor(string $capture, int $fullVersion, array $entryKeys): array
    {
        $results = [];
        $connection = $this->database->connection();

        foreach (array_chunk($entryKeys, self::RESULT_DELETE_BATCH_SIZE) as $batch) {
            foreach ($connection->table('sitemap_entry_result_candidates')
                ->useWritePdo()
                ->where('capture', $capture)
                ->where('full_version', $fullVersion)
                ->whereIn('entry_key', $batch)
                ->get(['entry_key', 'source_version', 'last_modified_at', 'url_data']) as $result) {
                $results[] = [
                    'entry_key' => $result->entry_key,
                    'source_version' => (int) $result->source_version,
                    'last_modified_at' => $result->last_modified_at,
                    'url_data' => $result->url_data,
                ];
            }
        }

        return $results;
    }

    /**
     * Write new entry data before the build takes the rebuild lock, so tracked-model saves never
     * wait for chunk writes. A build that cannot stage them discards them with discardEntryData().
     *
     * @param  list<EntryResultRow>  $changedResults
     * @return list<array{entry_key: string, source_version: int, last_modified_at: string|null, url_data: string}>
     */
    public function persistEntryData(Connection $connection, array $changedResults): array
    {
        return array_map(static function (array $result) use ($connection): array {
            $entry = $result['url_data'];

            return [
                ...$result,
                'url_data' => $entry instanceof RenderedEntry
                    ? $connection->transaction(static fn (): string => $entry->persist($connection))
                    : $entry,
            ];
        }, $changedResults);
    }

    /**
     * Remove entry data persisted by a build that lost the race to stage it.
     *
     * @param  list<EntryResultRow>  $changedResults  The results as rendered, before persistEntryData().
     */
    public function discardEntryData(Connection $connection, array $changedResults): void
    {
        foreach ($changedResults as $result) {
            if ($result['url_data'] instanceof RenderedEntry) {
                $result['url_data']->discard($connection);
            }
        }
    }

    /**
     * Persist rendered changes separately so a cache failure can retry without
     * replacing the currently published entry results.
     *
     * @param  list<array{entry_key: string, source_version: int, last_modified_at: string|null, url_data: string}>  $changedResults
     */
    public function stageCandidateResults(Connection $connection, string $capture, int $fullVersion, array $changedResults): void
    {
        $connection->table('sitemap_entry_result_candidates')
            ->where('capture', '!=', $capture)
            ->delete();

        foreach (array_chunk($changedResults, self::RESULT_WRITE_BATCH_SIZE) as $batch) {
            $rows = array_map(
                static fn (array $result): array => [
                    'capture' => $capture,
                    'full_version' => $fullVersion,
                    ...$result,
                ],
                $batch,
            );

            $connection->table('sitemap_entry_result_candidates')->upsert(
                $rows,
                ['capture', 'entry_key'],
                ['full_version', 'source_version', 'last_modified_at', 'url_data'],
            );
        }
    }

    /**
     * Store the new manifest and changed entries within the caller's publication transaction.
     *
     * @param  list<string>  $entryKeys
     * @param  list<EntryResultRow>  $changedResults
     * @return int The committed snapshot revision.
     */
    public function commitBuild(
        Connection $connection,
        array $entryKeys,
        SitemapRenderOptions $options,
        int $fullVersion,
        array $changedResults,
    ): int {
        $published = $this->lockSnapshot($connection);
        $revision = ($published->revision ?? 0) + 1;
        $snapshot = SitemapSnapshot::row($entryKeys, $options, $fullVersion, $revision);

        foreach (array_chunk($changedResults, self::RESULT_WRITE_BATCH_SIZE) as $batch) {
            $connection->table('sitemap_entry_results')->upsert(
                $batch,
                ['entry_key'],
                ['source_version', 'last_modified_at', 'url_data'],
            );
        }

        if ($published?->entry_keys !== $snapshot['entry_keys']) {
            $this->pruneObsoleteResults($connection, $entryKeys);
        }

        $connection->table('sitemap_snapshots')->upsert(
            [$snapshot],
            ['id'],
            ['entry_keys', 'render_options', 'full_version', 'revision'],
        );

        return $revision;
    }

    /** Builds publish one at a time, so no staged result outlives a committed build. */
    public function discardCandidateResults(Connection $connection): void
    {
        $connection->table('sitemap_entry_result_candidates')->delete();

        $referenced = [];
        foreach (['sitemap_entry_results', 'sitemap_entry_result_candidates'] as $table) {
            foreach ($connection->table($table)->where('url_data', 'like', 'chunks:%')->pluck('url_data') as $data) {
                $referenced[explode(':', $data)[1]] = true;
            }
        }

        foreach ($connection->table('sitemap_entry_chunks')->select('entry_id')->distinct()->pluck('entry_id') as $id) {
            if (! isset($referenced[$id])) {
                $connection->table('sitemap_entry_chunks')->where('entry_id', $id)->delete();
            }
        }
    }

    private function lockSnapshot(Connection $connection): ?SitemapSnapshot
    {
        // Readers and writers both lock the manifest before accessing its entry results.
        return SitemapSnapshot::on($connection->getNameWithReadWriteType())
            ->useWritePdo()
            ->lockForUpdate()
            ->find(SitemapSnapshot::ID);
    }

    /** @param list<string> $activeEntryKeys */
    private function pruneObsoleteResults(Connection $connection, array $activeEntryKeys): void
    {
        // Keep the active keys out of SQL so large manifests do not exceed bind limits.
        $activeKeys = array_fill_keys($activeEntryKeys, true);
        $obsoleteKeys = [];

        foreach ($connection->table('sitemap_entry_results')->pluck('entry_key') as $entryKey) {
            if (! isset($activeKeys[$entryKey])) {
                $obsoleteKeys[] = $entryKey;
            }
        }

        foreach (array_chunk($obsoleteKeys, self::RESULT_DELETE_BATCH_SIZE) as $batch) {
            $connection->table('sitemap_entry_results')->whereIn('entry_key', $batch)->delete();
        }
    }
}
