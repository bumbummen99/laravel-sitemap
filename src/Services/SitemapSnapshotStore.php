<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;

/**
 * @internal The committed snapshot: which entries the stored URLs belong to, how they are laid out,
 * its revision and its files. Builds lock it before they commit.
 */
class SitemapSnapshotStore
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly DurableSitemapFiles $files,
    ) {}

    /** The published snapshot, or null before the first build. */
    public function published(): ?SitemapSnapshot
    {
        return SitemapSnapshot::query()->useWritePdo()->find(SitemapSnapshot::ID);
    }

    /** The revision of the published snapshot, or null before the first build. */
    public function publishedRevision(?Connection $connection = null): ?int
    {
        $revision = SitemapSnapshot::on($connection?->getNameWithReadWriteType())
            ->useWritePdo()->whereKey(SitemapSnapshot::ID)->value('revision');

        return $revision === null ? null : (int) $revision;
    }

    /**
     * The published files and the publication they were committed with. Available at every step of
     * a build, which never changes the published files.
     *
     * @return array{publication: PublicationId, files: SitemapFiles}|null Null before the first build.
     */
    public function restorePublishedFiles(): ?array
    {
        $connection = $this->database->connection();

        // A publication may replace the files while they are read; the next attempt reads its files.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $publication = $this->publishedPublication();
            $files = $publication === null ? null : $this->files->published($connection);

            if ($publication === null || ($files !== null && $publication->equals($this->publishedPublication()))) {
                return $files === null ? null : ['publication' => $publication, 'files' => $files];
            }
        }

        return null;
    }

    /**
     * Run the callback while the snapshot is locked at the given revision, so no build can commit
     * in the meantime. Builds hold the same lock while they publish.
     *
     * @param  Closure(): bool  $callback
     */
    public function whileRevisionIsCurrent(int $revision, Closure $callback): bool
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Publish the sitemap outside a database transaction.');
        }

        return $connection->transaction(
            fn (): bool => $this->lock($connection)?->revision === $revision && $callback(),
        );
    }

    /** Lock the snapshot within the caller's transaction, before reading or changing the stored URLs. */
    public function lock(Connection $connection): ?SitemapSnapshot
    {
        return SitemapSnapshot::on($connection->getNameWithReadWriteType())
            ->useWritePdo()
            ->lockForUpdate()
            ->find(SitemapSnapshot::ID);
    }

    /**
     * Store the revision after the locked one and its files within the caller's transaction.
     *
     * @param  list<string>  $entryKeys
     * @param  PublicationId  $publication  The cache publication of the new revision.
     */
    public function commit(Connection $connection, ?int $lockedRevision, array $entryKeys, SitemapRenderOptions $options, PublicationId $publication, SitemapFiles $files): void
    {
        if ($publication->revision !== ($lockedRevision ?? 0) + 1) {
            throw new LogicException('The publication belongs to another revision.');
        }

        $connection->table('sitemap_snapshots')->upsert(
            [[...SitemapSnapshot::row($entryKeys, $options, $publication->revision), 'publication' => $publication->value]],
            ['id'],
            ['entry_keys', 'render_options', 'revision', 'publication'],
        );
        $this->files->publish($connection, $files);
    }

    /** The cache publication committed with the published revision, or null before the first build. */
    public function publishedPublication(): ?PublicationId
    {
        return PublicationId::parse(SitemapSnapshot::query()->useWritePdo()->whereKey(SitemapSnapshot::ID)->value('publication'));
    }
}
