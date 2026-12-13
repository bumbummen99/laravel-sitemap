<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Throwable;

/**
 * @internal Resolves a requested sitemap file: from this server's local copy of the publication the
 * cache pointer names, or else from the published files in the database.
 */
class SitemapReader
{
    public function __construct(
        private readonly SitemapSnapshotCache $cache,
        private readonly SitemapSnapshotStore $snapshots,
        private readonly LocalSitemapCopy $localCopy,
    ) {}

    /** Warm read: one small cache read and the local copy, without the database. */
    public function cached(string $filename, ?int $expectedRevision = null): ?PublishedFile
    {
        $active = $this->cache->activePublication($expectedRevision);

        return $active === null ? null : $this->localCopy->read($active->id, $filename)?->withUpdatePending($active->updatePending);
    }

    /**
     * Cold read of the requested file from the database, which fills the local copy and points
     * readers at the publication again after a lost cache.
     *
     * @return PublishedFile|null Null before the first build, or while lost files are repaired.
     */
    public function stored(string $filename): ?PublishedFile
    {
        try {
            $publication = $this->snapshots->publishedFiles($filename);
        } catch (LostSitemapFile $exception) {
            report($exception);
            $this->requestRepair();

            return null;
        }

        if ($publication === null) {
            return null;
        }

        $this->localCopy->install($publication->id, $publication->files);

        try {
            $this->cache->reconcileIfStale();
        } catch (Throwable $exception) {
            // Serving never depends on the pointer; the next read or build repairs it.
            report($exception);
        }

        return PublishedFile::from($publication->files, $filename);
    }

    public function published(string $filename, ?int $expectedRevision = null): ?PublishedFile
    {
        return $this->cached($filename, $expectedRevision) ?? $this->stored($filename);
    }

    /** A full rebuild stores every lost file again; the first reader to find them requests it. */
    private function requestRepair(): void
    {
        if ($this->cache->requestRepair()) {
            SitemapChanges::requestFullRebuild();
        }
    }
}
