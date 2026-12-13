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
     * The published files, all of them or only the requested one, with the publication they were
     * committed with. Available at every step of a build, which never changes the published files.
     *
     * @return SitemapPublication|null Null before the first build.
     */
    /**
     * @throws LostSitemapFile When a file of the publication is missing or damaged on the disk.
     */
    public function publishedFiles(?string $filename = null): ?SitemapPublication
    {
        $connection = $this->database->connection();

        // A publication may replace the files while they are read; the next attempt reads its files.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $publication = $this->publishedPublication();

            if ($publication === null) {
                return null;
            }

            $files = $this->files->published($connection, $filename);

            if ($publication->equals($this->publishedPublication())) {
                return $files === null
                    ? throw new LostSitemapFile("A file of the published sitemap [{$publication->value}] is missing or damaged on the disk.")
                    : new SitemapPublication($publication, $files);
            }
        }

        return null;
    }

    /**
     * Run the callback with the published publication while the snapshot is locked, so no build
     * can commit in the meantime. Builds hold the same lock while they commit.
     *
     * @template TValue
     *
     * @param  Closure(PublicationId|null): TValue  $callback
     * @return TValue
     */
    public function whilePublished(Closure $callback): mixed
    {
        $connection = $this->database->connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Publish the sitemap outside a database transaction.');
        }

        return $connection->transaction(
            fn (): mixed => $callback($this->lock($connection)?->publicationId()),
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
     * @param  PublicationId  $publication  Names the new revision's files for readers.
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

    /** The publication committed with the published revision, or null before the first build. */
    public function publishedPublication(): ?PublicationId
    {
        return PublicationId::parse(SitemapSnapshot::query()->useWritePdo()->whereKey(SitemapSnapshot::ID)->value('publication'));
    }
}
