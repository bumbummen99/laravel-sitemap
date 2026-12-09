<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Publishes sitemaps through the shared cache: payloads live under immutable keys, and a small
 * pointer names the active one together with the snapshot revision it was built from.
 */
class SitemapSnapshotCache
{
    public const string CACHE_KEY = 'sitemap.xml';

    public const string LOCK_KEY = 'sitemap:generate';

    public const string RESTORE_LOCK_KEY = 'sitemap:restore';

    public const int LOCK_TTL_SECONDS = 120;

    private const int RESTORE_LOCK_WAIT_SECONDS = 5;

    private const string PUBLICATION_CACHE_PREFIX = 'sitemap:publication:';

    private ?Repository $repository = null;

    public function __construct(private readonly SitemapSnapshotStore $snapshots) {}

    /** The active publication named by the cache pointer, or null on a cache miss. */
    public function activePublicationId(?int $minimumRevision = null): ?string
    {
        $value = $this->cache()->get(self::CACHE_KEY);
        $pointer = $this->pointer($value);

        if ($value !== null && $pointer === null && $this->legacyFiles($value) === null) {
            Log::warning('Ignoring an invalid cached sitemap publication.');
        }

        return $pointer !== null && ($minimumRevision === null || $pointer['revision'] >= $minimumRevision)
            ? $pointer['publication_id']
            : null;
    }

    /** @return array<string, string>|null XML files keyed by filename, or null when the payload is missing. */
    public function payload(string $publicationId): ?array
    {
        $files = $this->cache()->get($this->publicationCacheKey($publicationId));

        if ($this->isFileMap($files)) {
            return $files;
        }

        Log::warning('Ignoring a sitemap publication with a missing or invalid payload.');

        return null;
    }

    public function cached(?int $minimumRevision = null): ?SitemapPublication
    {
        $value = $this->cache()->get(self::CACHE_KEY);
        $pointer = $this->pointer($value);

        if ($minimumRevision !== null && ($pointer === null || $pointer['revision'] < $minimumRevision)) {
            return null;
        }

        if ($pointer === null) {
            $files = $this->legacyFiles($value);

            return $files === null ? null : new SitemapPublication(null, $files);
        }

        $files = $this->payload($pointer['publication_id']);

        return $files === null ? null : new SitemapPublication($pointer['publication_id'], $files);
    }

    /** @param array<string, string> $sitemaps */
    public function stagePublication(array $sitemaps): string
    {
        $publicationId = bin2hex(random_bytes(16));
        $key = $this->publicationCacheKey($publicationId);

        if (! $this->cache()->forever($key, $sitemaps)) {
            throw new RuntimeException('Failed to stage the sitemap publication.');
        }

        return $publicationId;
    }

    /**
     * Switch the cache pointer while the caller holds the snapshot lock at this revision.
     *
     * @return array{activated: bool, previous_publication_id: string|null}
     */
    public function activatePublication(int $revision, string $publicationId): array
    {
        $previousPointer = $this->storedPointer();

        if (($previousPointer['revision'] ?? 0) > $revision) {
            return ['activated' => false, 'previous_publication_id' => null];
        }

        $pointer = ['revision' => $revision, 'publication_id' => $publicationId];

        if (! $this->cache()->forever(self::CACHE_KEY, $pointer)) {
            throw new RuntimeException('Failed to publish the sitemap.');
        }

        return [
            'activated' => true,
            'previous_publication_id' => $previousPointer['publication_id'] ?? null,
        ];
    }

    /**
     * Remove an unreferenced payload. Cache cleanup must not fail sitemap publication.
     */
    public function discardPublication(?string $publicationId): void
    {
        if ($publicationId === null) {
            return;
        }

        try {
            if (($this->storedPointer()['publication_id'] ?? null) === $publicationId) {
                return;
            }

            $this->cache()->forget($this->publicationCacheKey($publicationId));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function generationLock(): Lock
    {
        return $this->lock(self::LOCK_KEY);
    }

    private function restoreLock(): Lock
    {
        return $this->lock(self::RESTORE_LOCK_KEY);
    }

    private function lock(string $key): Lock
    {
        $store = $this->cache()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        return $store->lock($key, self::LOCK_TTL_SECONDS);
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
        return $this->restoreLock()->block(self::RESTORE_LOCK_WAIT_SECONDS, $callback);
    }

    /** Restore the database snapshot while the caller owns the restore lock. */
    public function restoreUnlocked(?int $minimumRevision = null): ?SitemapPublication
    {
        return $this->cached($minimumRevision) ?? $this->restoreFromSnapshot();
    }

    /**
     * Like restore(), but also replaces a cached publication older than the stored snapshot. A cache
     * that was swapped for another endpoint, or restored from a backup, can hold an outdated pointer
     * that warm reads cannot detect without the database.
     */
    public function reconcile(): bool
    {
        return $this->whileRestoring(function (): bool {
            $store = $this->cache()->getStore();
            $value = $store->get(self::CACHE_KEY);
            $pointer = $this->pointer($value);
            $revision = $this->snapshots->publishedRevision();

            if ($pointer !== null
                && $pointer['revision'] >= ($revision ?? 0)
                && $this->hasPayload($pointer['publication_id'])) {
                return true;
            }

            if ($revision === null && $this->legacyFiles($value) !== null) {
                return true;
            }

            $restored = $this->restoreFromSnapshot();

            if ($restored !== null && $restored->id === null) {
                throw new RuntimeException('Failed to restore the sitemap publication to the cache.');
            }

            return $restored !== null;
        });
    }

    private function hasPayload(string $publicationId): bool
    {
        $store = $this->cache()->getStore();
        $key = $this->publicationCacheKey($publicationId);

        if ($store instanceof RedisStore) {
            return (bool) $store->connection()->command('exists', [$store->getPrefix().$key]);
        }

        return $this->isFileMap($store->get($key));
    }

    private function restoreFromSnapshot(): ?SitemapPublication
    {
        $published = $this->snapshots->restorePublishedFiles();

        if ($published === null) {
            return null;
        }

        $publicationId = $this->warm($published['revision'], $published['files']);

        return new SitemapPublication($publicationId, $published['files']);
    }

    /**
     * Publish a restored snapshot unless a build has committed a newer revision since it was read.
     * Warming is only an optimization: the stored snapshot is served even if the cache rejects it.
     *
     * @param  array<string, string>  $sitemaps
     */
    private function warm(int $revision, array $sitemaps): ?string
    {
        $publicationId = null;

        try {
            $publicationId = $this->stagePublication($sitemaps);
            $previousPublicationId = null;
            $activated = $this->snapshots->whileRevisionIsCurrent(
                $revision,
                function () use ($revision, $publicationId, &$previousPublicationId): bool {
                    $activation = $this->activatePublication($revision, $publicationId);

                    if (! $activation['activated']) {
                        return false;
                    }

                    $previousPublicationId = $activation['previous_publication_id'];

                    return true;
                },
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->discardPublication($publicationId);

            return null;
        }

        if (! $activated) {
            $this->discardPublication($publicationId);

            return null;
        }

        $this->discardPublication($previousPublicationId);

        return $publicationId;
    }

    /** @phpstan-assert-if-true array<string, string> $value */
    private function isFileMap(mixed $value): bool
    {
        if (! is_array($value) || ! isset($value['sitemap.xml'])) {
            return false;
        }

        foreach ($value as $filename => $xml) {
            if (! is_string($filename) || ! is_string($xml)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Earlier releases cached the XML itself under the pointer key; serve it until the next build.
     *
     * @return array<string, string>|null
     */
    private function legacyFiles(mixed $value): ?array
    {
        if (is_string($value)) {
            return ['sitemap.xml' => $value];
        }

        return $this->isFileMap($value) ? $value : null;
    }

    /** @return array{revision: int, publication_id: string}|null */
    private function pointer(mixed $value): ?array
    {
        if (! is_array($value)
            || count($value) !== 2
            || ! is_int($value['revision'] ?? null)
            || $value['revision'] < 0
            || ! is_string($value['publication_id'] ?? null)
            || preg_match('/\A[a-f0-9]{32}\z/', $value['publication_id']) !== 1) {
            return null;
        }

        return ['revision' => $value['revision'], 'publication_id' => $value['publication_id']];
    }

    /**
     * Read the pointer without cache events; used while publishing.
     *
     * @return array{revision: int, publication_id: string}|null
     */
    private function storedPointer(): ?array
    {
        return $this->pointer($this->cache()->getStore()->get(self::CACHE_KEY));
    }

    private function publicationCacheKey(string $publicationId): string
    {
        return self::PUBLICATION_CACHE_PREFIX.$publicationId;
    }

    private function cache(): Repository
    {
        return $this->repository ??= Cache::store(config('laravel-sitemap.cache_store'));
    }
}
