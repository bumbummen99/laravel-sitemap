<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderOptions;

/**
 * The published sitemap manifest: which entries it contains, how they are laid out,
 * and the full-rebuild revision its entries were rendered for.
 *
 * @property int $id
 * @property string $entry_keys
 * @property string $render_options
 * @property int $full_version
 */
class SitemapSnapshot extends Model
{
    public const int ID = 1;

    protected $table = 'sitemap_snapshots';

    public $timestamps = false;

    protected $casts = ['full_version' => 'integer'];

    /**
     * @param  list<string>  $entryKeys
     * @return array{id: int, entry_keys: string, render_options: string, full_version: int}
     */
    public static function row(array $entryKeys, SitemapRenderOptions $options, int $fullVersion): array
    {
        return [
            'id' => self::ID,
            'entry_keys' => json_encode($entryKeys, JSON_THROW_ON_ERROR),
            'render_options' => json_encode($options->toSnapshot(), JSON_THROW_ON_ERROR),
            'full_version' => $fullVersion,
        ];
    }

    /** @return non-empty-list<string> */
    public function entryKeys(): array
    {
        $entryKeys = json_decode($this->entry_keys, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($entryKeys) || ! array_is_list($entryKeys) || $entryKeys === []) {
            throw new RuntimeException('The sitemap snapshot has no entry manifest.');
        }

        $parsed = [];

        foreach ($entryKeys as $entryKey) {
            $parsed[] = is_string($entryKey)
                ? $entryKey
                : throw new RuntimeException('The sitemap snapshot has an invalid entry manifest.');
        }

        return $parsed;
    }

    public function renderOptions(): SitemapRenderOptions
    {
        return SitemapRenderOptions::fromSnapshot(json_decode($this->render_options, true, flags: JSON_THROW_ON_ERROR));
    }
}
