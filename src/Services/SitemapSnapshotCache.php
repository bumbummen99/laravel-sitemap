<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Publishes sitemaps through the shared cache: payloads live under immutable keys, and a small
 * pointer names the active one. Publication IDs carry the snapshot revision they were built from.
 */
class SitemapSnapshotCache
{
    public const string CACHE_KEY = 'sitemap.xml';

    public const string LOCK_KEY = 'sitemap:generate';

    public const string RESTORE_LOCK_KEY = 'sitemap:restore';

    /** Rewritten after every committed change; a publication remembers the value its build saw. */
    public const string CHANGE_KEY = 'sitemap:changed';

    public const string REFLECTED_CHANGE_KEY = 'sitemap:reflected';

    /** Held from a reader's build request until a build job finds nothing left to do. */
    public const string BUILD_REQUEST_KEY = 'sitemap:build-requested';

    public const int LOCK_TTL_SECONDS = SitemapCacheStore::LOCK_TTL_SECONDS;

    private const int RESTORE_LOCK_WAIT_SECONDS = 5;

    public function __construct(
        private readonly SitemapSnapshotStore $snapshots,
        private readonly CachedPublications $publications,
        private readonly SitemapCacheStore $store,
    ) {}

    /** The active publication named by the cache pointer, or null on a cache miss. */
    public function activePublicationId(?int $expectedRevision = null): ?PublicationId
    {
        return $this->activePublication($expectedRevision)?->id;
    }

    /** The active publication and whether a change it does not reflect was recorded, in one cache read. */
    public function activePublication(?int $expectedRevision = null): ?ActivePublication
    {
        $values = $this->store->repository()->many([self::CACHE_KEY, self::CHANGE_KEY, self::REFLECTED_CHANGE_KEY]);
        $publicationId = PublicationId::parse($values[self::CACHE_KEY]);

        if ($values[self::CACHE_KEY] !== null && $publicationId === null) {
            Log::warning('Ignoring an invalid cached sitemap publication.');
        }

        return $publicationId !== null && ($expectedRevision === null || $publicationId->revision === $expectedRevision)
            ? new ActivePublication($publicationId, $values[self::CHANGE_KEY] !== $values[self::REFLECTED_CHANGE_KEY])
            : null;
    }

    /**
     * Note a committed change, so readers tell clients a newer sitemap is on its way. A blind write:
     * writers never read or lock a shared value. Failing to note it only delays clients until max_age.
     */
    public function recordChange(): void
    {
        try {
            $this->store->repository()->forever(self::CHANGE_KEY, bin2hex(random_bytes(16)));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Whether a reader should queue a build: only the first reader until a build job settles the
     * request, so readers never queue more builds while one is queued, retried or running.
     */
    public function requestBuild(int $seconds): bool
    {
        return $this->store->repository()->add(self::BUILD_REQUEST_KEY, true, $seconds);
    }

    /** A build job found nothing left to do, so the next reader that needs a build may queue one. */
    public function settleBuildRequest(): void
    {
        $this->store->repository()->forget(self::BUILD_REQUEST_KEY);
    }

    /** The last noted change; a build reads it before reading page versions. */
    public function changeMarker(): ?string
    {
        $marker = $this->store->repository()->getStore()->get(self::CHANGE_KEY);

        return is_string($marker) ? $marker : null;
    }

    /** Mark the active publication as reflecting every change noted up to the given marker. */
    public function reflectChanges(?string $marker): void
    {
        try {
            $marker === null
                ? $this->store->repository()->forget(self::REFLECTED_CHANGE_KEY)
                : $this->store->repository()->forever(self::REFLECTED_CHANGE_KEY, $marker);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function cached(?int $expectedRevision = null): ?SitemapPublication
    {
        $publicationId = $this->activePublicationId($expectedRevision);
        $files = $publicationId === null ? null : $this->publications->read($publicationId);

        return $files === null ? null : new SitemapPublication($publicationId, $files);
    }

    public function generationLock(): Lock
    {
        return $this->store->lock(self::LOCK_KEY);
    }

    /**
     * Point readers at a staged publication if the snapshot is still at its revision, then remove
     * publications that can no longer become active. Must run outside a transaction.
     *
     * @return bool False when a newer build committed first; the staged publication is removed.
     */
    public function publish(PublicationId $publicationId): bool
    {
        $previousPublicationId = null;

        try {
            $activated = $this->snapshots->whileRevisionIsCurrent(
                $publicationId->revision,
                function () use ($publicationId, &$previousPublicationId): bool {
                    $previousPublicationId = $this->storedPointer();

                    // Database stores on MySQL report rewriting an unchanged value as a failed write.
                    if (! $this->store->repository()->forever(self::CACHE_KEY, $publicationId->value)
                        && ! $publicationId->equals($this->storedPointer())) {
                        throw new RuntimeException('Failed to publish the sitemap.');
                    }

                    return true;
                },
            );
        } catch (Throwable $exception) {
            $this->discardPublication($publicationId);

            throw $exception;
        }

        if (! $activated) {
            $this->discardPublication($publicationId);

            return false;
        }

        $this->discardPublication($previousPublicationId);

        try {
            // Superseded stagings can never activate, since the snapshot revision only grows.
            $this->publications->prune($this->storedPointer(), $publicationId->revision);
        } catch (Throwable $exception) {
            report($exception);
        }

        return true;
    }

    /** Remove an unreferenced payload. Cache cleanup must not fail sitemap publication. */
    public function discardPublication(?PublicationId $publicationId): void
    {
        if ($publicationId === null) {
            return;
        }

        try {
            if (! $publicationId->equals($this->storedPointer())) {
                $this->publications->discard($publicationId);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Remove superseded stagings and those of killed processes. The active publication is always kept. */
    public function pruneAbandonedPublications(): void
    {
        $this->publications->prune($this->storedPointer(), $this->snapshots->publishedRevision());
    }

    /** The published sitemap, or null before the first build. Warms the cache from the stored snapshot. */
    public function restore(): ?SitemapPublication
    {
        return $this->whileRestoring(fn (): ?SitemapPublication => $this->restoreUnlocked());
    }

    /**
     * Serialize cache restoration and let readers install the local copy before releasing the lock.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function whileRestoring(Closure $callback): mixed
    {
        return $this->store->lock(self::RESTORE_LOCK_KEY)->block(self::RESTORE_LOCK_WAIT_SECONDS, $callback);
    }

    /** Restore the database snapshot while the caller owns the restore lock. */
    public function restoreUnlocked(?int $expectedRevision = null): ?SitemapPublication
    {
        return $this->cached($expectedRevision) ?? $this->restoreFromSnapshot();
    }

    /**
     * Replace a cached publication that does not match the committed snapshot, including after
     * a cache swap or a database restore.
     */
    public function reconcile(): bool
    {
        return $this->whileRestoring(function (): bool {
            $pointer = $this->storedPointer();

            if ($pointer !== null
                && $pointer->revision === $this->snapshots->publishedRevision()
                && $this->publications->isComplete($pointer)) {
                return true;
            }

            $restored = $this->restoreFromSnapshot();

            if ($restored !== null && $restored->id === null) {
                throw new RuntimeException('Failed to restore the sitemap publication to the cache.');
            }

            return $restored !== null;
        });
    }

    /** Reconcile only when the pointer does not name the committed revision, e.g. after a failed publication. */
    public function reconcileIfStale(): void
    {
        if ($this->storedPointer()?->revision !== $this->snapshots->publishedRevision()) {
            $this->reconcile();
        }
    }

    private function restoreFromSnapshot(): ?SitemapPublication
    {
        $payload = $this->snapshots->publishedPublication();

        // The payload outlived its pointer: point at it again rather than read the stored files.
        if ($payload !== null && $this->publications->isComplete($payload) && $this->publish($payload)) {
            $files = $this->publications->read($payload);

            if ($files !== null) {
                return new SitemapPublication($payload, $files);
            }
        }

        $published = $this->snapshots->restorePublishedFiles();

        return $published === null ? null : new SitemapPublication($this->warm($published['publication'], $published['files']), $published['files']);
    }

    /**
     * Upload the stored files under their committed publication and point readers at it, unless a
     * build has committed a newer revision since. Warming is only an optimization: the stored files
     * are served even if the cache rejects them.
     */
    private function warm(PublicationId $publicationId, SitemapFiles $files): ?PublicationId
    {
        try {
            $this->publications->store($publicationId, $files);

            return $this->publish($publicationId) ? $publicationId : null;
        } catch (Throwable $exception) {
            $this->discardPublication($publicationId);
            report($exception);

            return null;
        }
    }

    /** Read the pointer without cache events; used while publishing. */
    private function storedPointer(): ?PublicationId
    {
        return PublicationId::parse($this->store->repository()->getStore()->get(self::CACHE_KEY));
    }
}
