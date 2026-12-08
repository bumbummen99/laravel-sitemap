<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Database\Connection;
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

    public function __construct(private Connection $database) {}

    /** @return array{results: list<RenderedEntry>, options: mixed}|null */
    public function loadPublished(): ?array
    {
        return $this->database->transaction(function (): ?array {
            $snapshot = $this->lockPublished();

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
                'results' => SitemapEntryResult::loadInManifestOrder($entryKeys, $this->database->getNameWithReadWriteType()),
                'options' => $options,
            ];
        });
    }

    /**
     * Replace the published manifest and changed results only if XML assembly succeeds.
     *
     * @param  list<string>  $entryKeys
     * @param  array<string, int|string|null>  $options
     * @param  list<VersionedEntry>  $updatedResults
     * @param  Closure(list<RenderedEntry>): array<string, string>  $assemble
     * @return array<string, string>
     */
    public function commitBuild(array $entryKeys, array $options, int $fullVersion, array $updatedResults, Closure $assemble): array
    {
        $entryManifest = json_encode($entryKeys, JSON_THROW_ON_ERROR);

        return $this->database->transaction(function () use ($entryKeys, $entryManifest, $options, $fullVersion, $updatedResults, $assemble): array {
            $snapshot = $this->lockPublished();

            foreach (array_chunk($updatedResults, self::RESULT_WRITE_BATCH_SIZE) as $batch) {
                $this->database->table('sitemap_entry_results')->upsert(
                    $batch,
                    ['entry_key'],
                    ['source_version', 'full_version', 'last_modified_at', 'url_data'],
                );
            }

            if ($snapshot === null
                || $snapshot->entry_keys !== $entryManifest
                || (int) $snapshot->full_version < $fullVersion) {
                $this->pruneObsoleteResults($entryKeys);
            }

            $this->database->table('sitemap_snapshots')->upsert(
                [[
                    'id' => 1,
                    'entry_keys' => $entryManifest,
                    'render_options' => json_encode($options, JSON_THROW_ON_ERROR),
                    'full_version' => $fullVersion,
                ]],
                ['id'],
                ['entry_keys', 'render_options', 'full_version'],
            );

            return $assemble(SitemapEntryResult::loadInManifestOrder($entryKeys, $this->database->getNameWithReadWriteType()));
        });
    }

    private function lockPublished(): ?SitemapSnapshot
    {
        // Readers and writers both lock the manifest before accessing its entry results.
        return SitemapSnapshot::on($this->database->getNameWithReadWriteType())->useWritePdo()->lockForUpdate()->find(1);
    }

    /** @param list<string> $activeEntryKeys */
    private function pruneObsoleteResults(array $activeEntryKeys): void
    {
        // Keep the active keys out of SQL so large manifests do not exceed bind limits.
        $activeKeys = array_fill_keys($activeEntryKeys, true);
        $obsoleteKeys = [];

        foreach ($this->database->table('sitemap_entry_results')->pluck('entry_key') as $entryKey) {
            if (! isset($activeKeys[$entryKey])) {
                $obsoleteKeys[] = $entryKey;
            }
        }

        foreach (array_chunk($obsoleteKeys, self::RESULT_DELETE_BATCH_SIZE) as $batch) {
            $this->database->table('sitemap_entry_results')->whereIn('entry_key', $batch)->delete();
        }
    }
}
