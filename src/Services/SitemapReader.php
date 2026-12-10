<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/**
 * @internal Resolves a requested sitemap file through the serving tiers: this server's local copy,
 * the shared cache, and finally the stored snapshot.
 */
class SitemapReader
{
    public function __construct(
        private readonly SitemapSnapshotCache $cache,
        private readonly CachedPublications $publications,
        private readonly LocalSitemapCopy $localCopy,
    ) {}

    /** Warm read: one small cache read, plus the payload when this server has not seen the publication yet. */
    public function cached(string $filename, ?int $expectedRevision = null): ?PublishedFile
    {
        $active = $this->cache->activePublication($expectedRevision);

        if ($active === null) {
            return null;
        }

        $file = $this->localCopy->read($active->id, $filename);

        if ($file !== null) {
            return $file->withUpdatePending($active->updatePending);
        }

        $files = $this->publications->read($active->id, $filename);

        if ($files === null) {
            return null;
        }

        $this->localCopy->install($active->id, $files);

        return PublishedFile::from($files, $filename)->withUpdatePending($active->updatePending);
    }

    /** Cold read from the stored snapshot, or null before the first build. */
    public function restored(string $filename, ?int $expectedRevision = null): ?PublishedFile
    {
        return $this->cache->whileRestoring(function () use ($filename, $expectedRevision): ?PublishedFile {
            $cached = $this->cached($filename, $expectedRevision);

            if ($cached !== null) {
                return $cached;
            }

            $publication = $this->cache->restoreUnlocked($expectedRevision);

            if ($publication === null) {
                return null;
            }

            if ($publication->id !== null) {
                $this->localCopy->install($publication->id, $publication->files);
            }

            return PublishedFile::from($publication->files, $filename);
        });
    }

    public function published(string $filename, ?int $expectedRevision = null): ?PublishedFile
    {
        return $this->cached($filename, $expectedRevision) ?? $this->restored($filename, $expectedRevision);
    }
}
