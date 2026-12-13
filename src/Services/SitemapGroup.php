<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use LogicException;

/**
 * @internal Names the child sitemaps of URL groups. Ungrouped URLs fill sitemap_{part}.xml; a group
 * fills sitemap-{group}.xml and, beyond the limits of one file, sitemap-{group}_{part}.xml.
 */
final class SitemapGroup
{
    public const int MAX_LENGTH = 64;

    /** Lowercase, so names never collide on case-insensitive file systems; no '_', which separates the part. */
    private const string PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** Matches every child sitemap name the routes serve. */
    public const string FILENAME_PATTERN = '/\Asitemap(?:_\d+|-[a-z0-9]+(?:-[a-z0-9]+)*(?:_\d+)?)?\.xml\z/';

    /**
     * The group an entry chose for a URL; '' lists it with the ungrouped URLs.
     *
     * @throws LogicException When the name is not a lowercase slug of up to 64 characters.
     */
    public static function parse(?string $group, string $entryClass): string
    {
        if ($group === null) {
            return '';
        }

        if (strlen($group) > self::MAX_LENGTH || preg_match(self::PATTERN, $group) !== 1) {
            throw new LogicException("The sitemap group [{$group}] of {$entryClass} must be a lowercase slug of up to ".self::MAX_LENGTH.' letters, digits and dashes.');
        }

        return $group;
    }

    public static function fileName(string $group, int $part): string
    {
        return 'sitemap'.self::routeSuffix($group, $part).'.xml';
    }

    /** The part of the file name the chunk or group route receives. */
    public static function routeParameter(string $group, int $part): string
    {
        return $group === '' ? (string) $part : ($part === 0 ? $group : "{$group}_{$part}");
    }

    private static function routeSuffix(string $group, int $part): string
    {
        return $group === '' ? "_{$part}" : '-'.self::routeParameter($group, $part);
    }
}
