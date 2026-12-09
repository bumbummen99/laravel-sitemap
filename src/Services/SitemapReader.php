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
        private readonly LocalSitemapCopy $localCopy,
    ) {}

    /** Warm read: one small cache read, plus the payload when this server has not seen the publication yet. */
    public function cached(string $filename, ?int $minimumRevision = null): ?PublishedFile
    {
        $publicationId = $this->cache->activePublicationId($minimumRevision);

        if ($publicationId === null) {
            return null;
        }

        $file = $this->localCopy->read($publicationId, $filename);

        if ($file !== null) {
            return $file;
        }

        $files = $this->cache->payload($publicationId);

        if ($files === null) {
            return null;
        }

        $this->localCopy->install($publicationId, $files);

        return PublishedFile::from($files, $filename);
    }

    /** Cold read from the stored snapshot, or null before the first build. */
    public function restored(string $filename, ?int $minimumRevision = null): ?PublishedFile
    {
        return $this->cache->whileRestoring(function () use ($filename, $minimumRevision): ?PublishedFile {
            $cached = $this->cached($filename, $minimumRevision);

            if ($cached !== null) {
                return $cached;
            }

            $publication = $this->cache->restoreUnlocked($minimumRevision);

            if ($publication === null) {
                return null;
            }

            if ($publication->id !== null) {
                $this->localCopy->install($publication->id, $publication->files);
            }

            return PublishedFile::from($publication->files, $filename);
        });
    }

    public function published(string $filename, ?int $minimumRevision = null): ?PublishedFile
    {
        return $this->cached($filename, $minimumRevision) ?? $this->restored($filename, $minimumRevision);
    }
}
