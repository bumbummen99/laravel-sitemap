<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The small shared state readers check on every request: a pointer naming the active publication,
 * whose files live in the database and each server's local copy, and markers noting whether a
 * newer one is on its way. Also holds the generation lock.
 */
class SitemapSnapshotCache
{
    public const string CACHE_KEY = 'sitemap.xml';

    public const string LOCK_KEY = 'sitemap:generate';

    /** Rewritten after every committed change; a publication remembers the value its build saw. */
    public const string CHANGE_KEY = 'sitemap:changed';

    public const string REFLECTED_CHANGE_KEY = 'sitemap:reflected';

    /** Held from a reader's build request until a build job finds nothing left to do. */
    public const string BUILD_REQUEST_KEY = 'sitemap:build-requested';

    /** Held after a reader requested a full rebuild to repair lost files, so readers request it once. */
    public const string REPAIR_REQUEST_KEY = 'sitemap:repair-requested';

    private const int REPAIR_REQUEST_SECONDS = 300;

    public const int LOCK_TTL_SECONDS = SitemapCacheStore::LOCK_TTL_SECONDS;

    public function __construct(
        private readonly SitemapSnapshotStore $snapshots,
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

    /** Whether this reader is the first in a while to find lost files, so it requests the repair. */
    public function requestRepair(): bool
    {
        return $this->store->repository()->add(self::REPAIR_REQUEST_KEY, true, self::REPAIR_REQUEST_SECONDS);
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

    public function generationLock(): Lock
    {
        return $this->store->lock(self::LOCK_KEY);
    }

    /**
     * Point readers at the committed publication, unless the pointer names it already. Runs under
     * the snapshot lock, so it never points readers back at a publication a build has replaced.
     * Must run outside a transaction.
     *
     * @return PublicationId|null The committed publication, or null before the first build.
     */
    public function reconcile(): ?PublicationId
    {
        return $this->snapshots->whilePublished(function (?PublicationId $published): ?PublicationId {
            if ($this->pointsAt($published)) {
                return $published;
            }

            $repository = $this->store->repository();

            // Verified rather than trusting the result, which stores report inconsistently, e.g. MySQL upserts of an unchanged value.
            $published === null ? $repository->forget(self::CACHE_KEY) : $repository->forever(self::CACHE_KEY, $published->value);

            return $this->pointsAt($published) ? $published : throw new RuntimeException('Failed to point readers at the published sitemap.');
        });
    }

    /** Reconcile only when the pointer does not name the committed publication, e.g. after a lost cache. */
    public function reconcileIfStale(): void
    {
        if (! $this->pointsAt($this->snapshots->publishedPublication())) {
            $this->reconcile();
        }
    }

    /** @phpstan-impure Reads the pointer, which other processes change. */
    private function pointsAt(?PublicationId $publication): bool
    {
        $pointer = $this->storedPointer();

        return $publication === null ? $pointer === null : $publication->equals($pointer);
    }

    /** Read the pointer without cache events; used while publishing. */
    private function storedPointer(): ?PublicationId
    {
        return PublicationId::parse($this->store->repository()->getStore()->get(self::CACHE_KEY));
    }
}
