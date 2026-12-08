<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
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

    /** @return array<string, string>|null XML files keyed by filename, or null before the first build. */
    public function restorePublishedFiles(): ?array
    {
        $connection = $this->database->connection();

        $published = $connection->transaction(function () use ($connection): ?array {
            $snapshot = $this->lockSnapshot($connection);

            return $snapshot === null ? null : [
                'entries' => SitemapEntryResult::renderedInOrder($snapshot->entryKeys(), $connection->getNameWithReadWriteType()),
                'options' => $snapshot->renderOptions(),
            ];
        });

        return $published === null ? null : $this->renderer->assemble($published['entries'], $published['options']);
    }

    /**
     * Load staged results that belong to this exact rebuild request.
     *
     * @param  list<string>  $entryKeys
     * @return list<EntryResultRow>
     */
    public function candidateResultsFor(int $requestedVersion, int $fullVersion, array $entryKeys): array
    {
        $results = [];
        $connection = $this->database->connection();

        foreach (array_chunk($entryKeys, self::RESULT_DELETE_BATCH_SIZE) as $batch) {
            foreach ($connection->table('sitemap_entry_result_candidates')
                ->useWritePdo()
                ->where('requested_version', $requestedVersion)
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
     * Persist rendered changes separately so a cache failure can retry without
     * replacing the currently published entry results.
     *
     * @param  list<EntryResultRow>  $changedResults
     */
    public function stageCandidateResults(int $requestedVersion, int $fullVersion, array $changedResults): void
    {
        $connection = $this->database->connection();

        $connection->transaction(function () use ($connection, $requestedVersion, $fullVersion, $changedResults): void {
            $connection->table('sitemap_entry_result_candidates')
                ->where('requested_version', '<', $requestedVersion)
                ->delete();

            foreach (array_chunk($changedResults, self::RESULT_WRITE_BATCH_SIZE) as $batch) {
                $rows = array_map(
                    static fn (array $result): array => [
                        'requested_version' => $requestedVersion,
                        'full_version' => $fullVersion,
                        ...$result,
                    ],
                    $batch,
                );

                $connection->table('sitemap_entry_result_candidates')->upsert(
                    $rows,
                    ['requested_version', 'entry_key'],
                    ['full_version', 'source_version', 'last_modified_at', 'url_data'],
                );
            }
        });
    }

    /**
     * Store the new manifest and changed entries within the caller's publication transaction.
     *
     * @param  list<string>  $entryKeys
     * @param  list<EntryResultRow>  $changedResults
     */
    public function commitBuild(
        Connection $connection,
        array $entryKeys,
        SitemapRenderOptions $options,
        int $fullVersion,
        array $changedResults,
    ): void {
        $published = $this->lockSnapshot($connection);
        $snapshot = SitemapSnapshot::row($entryKeys, $options, $fullVersion);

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
            ['entry_keys', 'render_options', 'full_version'],
        );
    }

    public function discardCandidateResults(Connection $connection, int $requestedVersion): void
    {
        $connection->table('sitemap_entry_result_candidates')
            ->where('requested_version', '<=', $requestedVersion)
            ->delete();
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
