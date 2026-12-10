<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Enums;

/**
 * @internal The steps of a build, in order. Each runs in bounded batches that record their
 * progress, so a build of any size finishes across several jobs.
 */
enum BuildStep: string
{
    /** Render the outdated entries into staged URLs; the published URLs stay untouched. */
    case Render = 'render';

    /** Unplace every URL, because the render options changed. */
    case Reset = 'reset';

    /** Store the staged URLs of an entry that differ from its stored ones. */
    case Insert = 'insert';

    /** Delete the stored URLs of an entry that its staged URLs no longer contain. */
    case Delete = 'delete';

    /** Delete the URLs of entries that are no longer configured. */
    case Remove = 'remove';

    /** Delete the staged URLs. */
    case Discard = 'discard';

    /** Place unplaced URLs in child sitemaps with room. */
    case Place = 'place';

    /** Re-assemble each changed child sitemap and upload it to the cache. */
    case Assemble = 'assemble';

    /** Commit the snapshot, consume the changes and point readers at the new files. */
    case Publish = 'publish';

    /** Whether the stored URLs may differ from the published sitemap, so it cannot be restored from them. */
    public function changesStoredUrls(): bool
    {
        return $this !== self::Render;
    }
}
