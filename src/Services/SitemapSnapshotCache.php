<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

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

    public const int LOCK_TTL_SECONDS = 120;

    private const string PUBLICATION_CACHE_PREFIX = 'sitemap:publication:';

    private ?Repository $repository = null;

    public function __construct(private readonly SitemapSnapshotStore $snapshots) {}

    /** The active publication named by the cache pointer, or null on a cache miss. */
    public function activePublicationId(): ?string
    {
        $value = $this->cache()->get(self::CACHE_KEY);
        $pointer = $this->pointer($value);

        if ($value !== null && $pointer === null && $this->legacyFiles($value) === null) {
            Log::warning('Ignoring an invalid cached sitemap publication.');
        }

        return $pointer['publication_id'] ?? null;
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

    public function cached(): ?SitemapPublication
    {
        $value = $this->cache()->get(self::CACHE_KEY);
        $publicationId = $this->pointer($value)['publication_id'] ?? null;

        if ($publicationId === null) {
            $legacyFiles = $this->legacyFiles($value);

            return $legacyFiles === null ? null : new SitemapPublication(null, $legacyFiles);
        }

        $files = $this->payload($publicationId);

        return $files === null ? null : new SitemapPublication($publicationId, $files);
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
     * @return string|null The previously active payload.
     */
    public function activatePublication(int $revision, string $publicationId): ?string
    {
        $previousPublicationId = $this->storedPointer()['publication_id'] ?? null;
        $pointer = ['revision' => $revision, 'publication_id' => $publicationId];

        if (! $this->cache()->forever(self::CACHE_KEY, $pointer)) {
            throw new RuntimeException('Failed to publish the sitemap.');
        }

        return $previousPublicationId;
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
        $store = $this->cache()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        return $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);
    }

    /** The published sitemap, or null before the first build. Warms the cache from the stored snapshot. */
    public function restore(): ?SitemapPublication
    {
        return $this->restoreFromSnapshot(replaceOlderRevision: false);
    }

    /**
     * Like restore(), but also replaces a cached publication older than the stored snapshot. A cache
     * that was swapped for another endpoint, or restored from a backup, can hold an outdated pointer
     * that warm reads cannot detect without the database.
     */
    public function reconcile(): ?SitemapPublication
    {
        $cached = $this->cached();

        return $cached !== null && ! $this->isBehindSnapshot()
            ? $cached
            : $this->restoreFromSnapshot(replaceOlderRevision: true);
    }

    private function restoreFromSnapshot(bool $replaceOlderRevision): ?SitemapPublication
    {
        // The lock only keeps concurrent cold readers from warming the same publication;
        // the snapshot revision orders warming against builds.
        $lock = $this->generationLock();
        $canWarm = $lock->get();

        try {
            $cached = $this->cached();

            if ($cached !== null && ! ($replaceOlderRevision && $this->isBehindSnapshot())) {
                return $cached;
            }

            $published = $this->snapshots->restorePublishedFiles();

            if ($published === null) {
                return null;
            }

            $publicationId = $canWarm ? $this->warm($published['revision'], $published['files']) : null;

            return new SitemapPublication($publicationId, $published['files']);
        } finally {
            if ($canWarm) {
                $lock->release();
            }
        }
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
                    if (($this->storedPointer()['revision'] ?? 0) > $revision) {
                        return false;
                    }

                    $previousPublicationId = $this->activatePublication($revision, $publicationId);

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

    /** Legacy values carry no revision and are served until the next build. */
    private function isBehindSnapshot(): bool
    {
        $pointer = $this->storedPointer();

        return $pointer !== null && $pointer['revision'] < ($this->snapshots->publishedRevision() ?? 0);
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
