<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * @property string $entry_key
 * @property int $source_version
 * @property int $full_version
 * @property string|null $last_modified_at
 * @property string $url_data
 *
 * @phpstan-type RenderedEntry array{entry_key: string, last_modified_at: ?string, url_data: string}
 * @phpstan-type VersionedEntry array{entry_key: string, last_modified_at: ?string, url_data: string, source_version: int, full_version: int}
 */
class SitemapEntryResult extends Model
{
    private const int READ_BATCH_SIZE = 500;

    protected $table = 'sitemap_entry_results';

    protected $primaryKey = 'entry_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @param  list<string>  $entryKeys
     * @return array<string, self>
     */
    public static function loadByEntryKey(array $entryKeys, ?string $connection = null): array
    {
        $results = [];

        foreach (array_chunk($entryKeys, self::READ_BATCH_SIZE) as $batch) {
            foreach (self::on($connection)->useWritePdo()->whereKey($batch)->get() as $result) {
                $results[$result->entry_key] = $result;
            }
        }

        return $results;
    }

    /**
     * Load results in manifest order, which also decides which duplicate URL wins.
     *
     * @param  list<string>  $entryKeys
     * @return list<RenderedEntry>
     */
    public static function loadInManifestOrder(array $entryKeys, ?string $connection = null): array
    {
        $resultsByKey = self::loadByEntryKey($entryKeys, $connection);
        $results = [];

        foreach ($entryKeys as $entryKey) {
            $result = $resultsByKey[$entryKey] ?? throw new RuntimeException(
                "Persisted sitemap snapshot references missing entry {$entryKey}.",
            );
            $results[] = [
                'entry_key' => $entryKey,
                'last_modified_at' => $result->last_modified_at,
                'url_data' => $result->url_data,
            ];
        }

        return $results;
    }
}
