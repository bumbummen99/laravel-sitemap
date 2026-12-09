<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Services\RenderedEntry;

/**
 * The stored rendering of one configured entry, and the page revision it was rendered from.
 *
 * @property string $entry_key
 * @property int $source_version
 * @property string|null $last_modified_at
 * @property string $url_data
 *
 * @phpstan-type EntryResultRow array{entry_key: string, source_version: int, last_modified_at: string|null, url_data: string|RenderedEntry}
 */
class SitemapEntryResult extends Model
{
    private const int READ_BATCH_SIZE = 500;

    protected $table = 'sitemap_entry_results';

    protected $primaryKey = 'entry_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['source_version' => 'integer'];

    /** @return EntryResultRow */
    public static function row(string $entryKey, int $sourceVersion, RenderedEntry $entry): array
    {
        return ['entry_key' => $entryKey, 'source_version' => $sourceVersion, ...$entry->toStorage()];
    }

    /**
     * Load only the revisions needed to decide which entries to render again.
     *
     * @param  list<string>  $entryKeys
     * @return array<string, int>
     */
    public static function sourceVersionsFor(array $entryKeys): array
    {
        $versions = [];

        foreach (self::loadByEntryKey($entryKeys, null, ['entry_key', 'source_version']) as $entryKey => $result) {
            $versions[$entryKey] = $result->source_version;
        }

        return $versions;
    }

    /**
     * Load rendered entries in manifest order, which also decides which duplicate URL wins.
     *
     * @param  list<string>  $entryKeys
     * @param  list<EntryResultRow>  $changedResults
     * @return list<RenderedEntry>
     */
    public static function renderedInOrder(array $entryKeys, string $connection, array $changedResults = []): array
    {
        $changedEntries = [];

        foreach ($changedResults as $result) {
            $changedEntries[$result['entry_key']] = $result['url_data'] instanceof RenderedEntry ? $result['url_data'] : RenderedEntry::fromStorage(
                $result['last_modified_at'],
                $result['url_data'],
                $connection,
            );
        }

        $unchangedKeys = array_values(array_diff($entryKeys, array_keys($changedEntries)));
        $resultsByKey = self::loadByEntryKey($unchangedKeys, $connection, ['entry_key', 'last_modified_at', 'url_data']);
        $entries = [];

        foreach ($entryKeys as $entryKey) {
            if (isset($changedEntries[$entryKey])) {
                $entries[] = $changedEntries[$entryKey];

                continue;
            }

            $result = $resultsByKey[$entryKey] ?? throw new RuntimeException(
                "The sitemap snapshot references missing entry {$entryKey}.",
            );
            $entries[] = RenderedEntry::fromStorage($result->last_modified_at, $result->url_data, $connection);
        }

        return $entries;
    }

    /**
     * @param  list<string>  $entryKeys
     * @param  list<string>  $columns
     * @return array<string, self>
     */
    private static function loadByEntryKey(array $entryKeys, ?string $connection, array $columns): array
    {
        $results = [];

        foreach (array_chunk($entryKeys, self::READ_BATCH_SIZE) as $batch) {
            foreach (self::on($connection)->useWritePdo()->whereKey($batch)->get($columns) as $result) {
                $results[$result->entry_key] = $result;
            }
        }

        return $results;
    }
}
