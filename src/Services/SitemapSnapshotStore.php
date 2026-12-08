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
     * Store changed entries and the new manifest, but only if the complete sitemap assembles.
     *
     * @param  list<string>  $entryKeys
     * @param  list<EntryResultRow>  $changedResults
     * @return array<string, string> XML files keyed by filename.
     */
    public function commitBuild(
        array $entryKeys,
        SitemapRenderOptions $options,
        int $fullVersion,
        array $changedResults,
    ): array {
        $connection = $this->database->connection();

        return $connection->transaction(function () use ($connection, $entryKeys, $options, $fullVersion, $changedResults): array {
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

            // An assembly failure rolls back this transaction and keeps the previous publication.
            return $this->renderer->assemble(
                SitemapEntryResult::renderedInOrder($entryKeys, $connection->getNameWithReadWriteType()),
                $options,
            );
        });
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
