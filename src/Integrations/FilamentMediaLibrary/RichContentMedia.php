<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Integrations\FilamentMediaLibrary;

use RalphJSmit\Filament\Explore\Data\FileData;
use RalphJSmit\Filament\Explore\Filament\Forms\Components\RichEditor\Plugins\FilePlugin;

/**
 * Reads the media library items embedded in Filament RichEditor content stored by the
 * Filament Media Library MediaLibraryItemDriver, for use in UsesSitemapMedia.
 */
final class RichContentMedia
{
    private const string ITEM_PREFIX = 'media-library-item:';

    /**
     * @param  string|array<mixed>|null  $content  Stored HTML or the decoded JSON document.
     * @return list<string> MediaLibraryItem keys.
     */
    public static function itemKeys(string|array|null $content): array
    {
        $ids = is_array($content) ? self::jsonImageIds($content) : self::htmlImageIds($content ?? '');
        $keys = [];

        foreach ($ids as $id) {
            if (($key = self::itemKey($id)) !== null) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }

    private static function itemKey(string $id): ?string
    {
        [$hash] = FilePlugin::parseCompositeId($id);
        $key = FileData::ensureDecryptedKeyHash($hash);

        // Uploaded attachments store the plain item key; picked files store the full driver key.
        if (! str_contains($key, ':')) {
            return $key !== '' ? $key : null;
        }

        return str_starts_with($key, self::ITEM_PREFIX) && strlen($key) > strlen(self::ITEM_PREFIX)
            ? substr($key, strlen(self::ITEM_PREFIX))
            : null;
    }

    /** @return list<string> */
    private static function htmlImageIds(string $html): array
    {
        preg_match_all('/<img\b[^>]*?\sdata-id\s*=\s*(["\'])(.*?)\1/is', $html, $matches);

        return array_map(static fn (string $id): string => html_entity_decode($id, ENT_QUOTES | ENT_HTML5), $matches[2]);
    }

    /**
     * @param  array<mixed>  $node
     * @return list<string>
     */
    private static function jsonImageIds(array $node): array
    {
        $ids = [];

        if (($node['type'] ?? null) === 'image' && is_array($node['attrs'] ?? null) && is_string($node['attrs']['id'] ?? null)) {
            $ids[] = $node['attrs']['id'];
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                array_push($ids, ...self::jsonImageIds($child));
            }
        }

        return $ids;
    }
}
