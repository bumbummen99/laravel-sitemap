<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;

/**
 * @phpstan-import-type RenderedEntry from SitemapEntryResult
 * @phpstan-import-type VersionedEntry from SitemapEntryResult
 */
class SitemapSnapshotStore
{
    private const int RESULT_WRITE_BATCH_SIZE = 50;

    private const int RESULT_DELETE_BATCH_SIZE = 500;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly SitemapRenderer $renderer,
    ) {}

    /** @return array<string, string>|null XML files keyed by filename, or null before the first build. */
    public function restorePublishedFiles(): ?array
    {
        $snapshot = $this->loadPublished();

        return $snapshot === null
            ? null
            : $this->renderer->assemble($snapshot['results'], $snapshot['options']);
    }

    public function publishedFullVersion(): int
    {
        $connection = $this->database->connection();

        return (int) ($connection->table('sitemap_snapshots')->useWritePdo()->value('full_version') ?? 0);
    }

    /** @return array{results: array<string, RenderedEntry>, options: SitemapRenderOptions}|null */
    private function loadPublished(): ?array
    {
        $connection = $this->database->connection();

        return $connection->transaction(function () use ($connection): ?array {
            $snapshot = $this->lockPublished($connection);

            if ($snapshot === null) {
                return null;
            }

            $entryKeys = json_decode($snapshot->entry_keys, true, flags: JSON_THROW_ON_ERROR);
            $options = json_decode($snapshot->render_options, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($entryKeys) || ! array_is_list($entryKeys) || $entryKeys === []) {
                throw new RuntimeException('The persisted sitemap snapshot has no entry manifest.');
            }

            foreach ($entryKeys as $entryKey) {
                if (! is_string($entryKey)) {
                    throw new RuntimeException('The persisted sitemap snapshot has an invalid entry manifest.');
                }
            }

            return [
                'results' => SitemapEntryResult::loadInManifestOrder($entryKeys, $connection->getNameWithReadWriteType()),
                'options' => SitemapRenderOptions::fromSnapshot($options),
            ];
        });
    }

    /**
     * Replace the published manifest and changed results only if XML assembly succeeds.
     *
     * @param  list<string>  $entryKeys
     * @param  list<VersionedEntry>  $updatedResults
     * @return array<string, string> XML files keyed by filename.
     */
    public function commitBuild(
        array $entryKeys,
        SitemapRenderOptions $options,
        int $fullVersion,
        array $updatedResults,
    ): array {
        $entryManifest = json_encode($entryKeys, JSON_THROW_ON_ERROR);
        $renderOptions = json_encode($options->toSnapshot(), JSON_THROW_ON_ERROR);
        $connection = $this->database->connection();

        return $connection->transaction(function () use ($connection, $entryKeys, $entryManifest, $renderOptions, $options, $fullVersion, $updatedResults): array {
            $snapshot = $this->lockPublished($connection);

            foreach (array_chunk($updatedResults, self::RESULT_WRITE_BATCH_SIZE) as $batch) {
                $connection->table('sitemap_entry_results')->upsert(
                    $batch,
                    ['entry_key'],
                    ['source_version', 'last_modified_at', 'url_data'],
                );
            }

            $manifestChanged = $snapshot === null || $snapshot->entry_keys !== $entryManifest;

            if ($manifestChanged) {
                $this->pruneObsoleteResults($connection, $entryKeys);
            }

            if (
                $manifestChanged
                || $snapshot->render_options !== $renderOptions
                || (int) $snapshot->full_version !== $fullVersion
            ) {
                $connection->table('sitemap_snapshots')->upsert(
                    [[
                        'id' => 1,
                        'entry_keys' => $entryManifest,
                        'render_options' => $renderOptions,
                        'full_version' => $fullVersion,
                    ]],
                    ['id'],
                    ['entry_keys', 'render_options', 'full_version'],
                );
            }

            return $this->renderer->assemble(
                SitemapEntryResult::loadInManifestOrder($entryKeys, $connection->getNameWithReadWriteType()),
                $options,
            );
        });
    }

    private function lockPublished(Connection $connection): ?SitemapSnapshot
    {
        // Readers and writers both lock the manifest before accessing its entry results.
        return SitemapSnapshot::on($connection->getNameWithReadWriteType())->useWritePdo()->lockForUpdate()->find(1);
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
