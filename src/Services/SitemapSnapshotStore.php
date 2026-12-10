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
 * and its revision. Readers and builds lock it before they access the stored URLs.
 */
class SitemapSnapshotStore
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly SitemapLayout $layout,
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
     * @return array{revision: int, files: SitemapFiles}|null The published revision and its
     *                                                        XML files, or null before the first build.
     */
    public function restorePublishedFiles(): ?array
    {
        $connection = $this->database->connection();

        return $connection->transaction(function () use ($connection): ?array {
            $snapshot = $this->lock($connection);

            return $snapshot === null ? null : [
                'revision' => $snapshot->revision,
                'files' => $this->layout->restore($connection, $snapshot->renderOptions()),
            ];
        });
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
     * Store the revision after the locked one within the caller's transaction.
     *
     * @param  list<string>  $entryKeys
     * @return int The committed revision.
     */
    public function commit(Connection $connection, ?int $lockedRevision, array $entryKeys, SitemapRenderOptions $options): int
    {
        $revision = ($lockedRevision ?? 0) + 1;

        $connection->table('sitemap_snapshots')->upsert(
            [SitemapSnapshot::row($entryKeys, $options, $revision)],
            ['id'],
            ['entry_keys', 'render_options', 'revision'],
        );

        return $revision;
    }
}
