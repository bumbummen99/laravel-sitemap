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

    private const string REGISTRY_KEY = 'sitemap:publications';

    private const string REGISTRY_LOCK_KEY = 'sitemap:publications:lock';

    // Far beyond the lock TTL and job timeout, so only publications of killed processes qualify.
    private const int ABANDONED_PUBLICATION_SECONDS = 3600;

    private const int CHUNK_BYTES = TemporarySitemapStream::CHUNK_BYTES;

    private ?Repository $repository = null;

    public function __construct(private readonly SitemapSnapshotStore $snapshots) {}

    /** The active publication named by the cache pointer, or null on a cache miss. */
    public function activePublicationId(?int $expectedRevision = null): ?string
    {
        $value = $this->cache()->get(self::CACHE_KEY);
        $pointer = $this->pointer($value);

        if ($value !== null && $pointer === null && $this->legacyFiles($value) === null) {
            Log::warning('Ignoring an invalid cached sitemap publication.');
        }

        return $pointer !== null && ($expectedRevision === null || $pointer['revision'] === $expectedRevision)
            ? $pointer['publication_id']
            : null;
    }

    /** Disk-backed files, or null when part of the publication is missing. */
    public function payload(string $publicationId, ?string $filename = null): ?SitemapFiles
    {
        $files = $this->cache()->get($this->publicationCacheKey($publicationId));

        if ($this->isFileMap($files)) {
            return SitemapFiles::fromArray($files);
        }

        $manifest = $this->manifest($files);

        if ($manifest !== null) {
            $publication = new SitemapFiles;
            $publication->expect(array_map(fn (array $metadata): string => $metadata['hash'], $manifest));
            foreach ($manifest as $name => $metadata) {
                if ($filename !== null && $name !== $filename) {
                    continue;
                }

                $stream = new TemporarySitemapStream;
                for ($index = 0; $index < $metadata['chunks']; $index++) {
                    $data = $this->cache()->get($this->fileChunkKey($publicationId, $name, $index));

                    if (! is_string($data)) {
                        Log::warning('A sitemap file has a missing cache chunk.');

                        return null;
                    }
                    $stream->append($data);
                }

                if ($stream->size() !== $metadata['size'] || $stream->hash() !== $metadata['hash']) {
                    Log::warning('A sitemap file has invalid cache chunks.');

                    return null;
                }
                $publication->add($name, $stream);
            }

            return $publication;
        }

        Log::warning('Ignoring a sitemap publication with a missing or invalid payload.');

        return null;
    }

    public function cached(?int $expectedRevision = null): ?SitemapPublication
    {
        $value = $this->cache()->get(self::CACHE_KEY);
        $pointer = $this->pointer($value);

        if ($expectedRevision !== null && ($pointer['revision'] ?? null) !== $expectedRevision) {
            return null;
        }

        if ($pointer === null) {
            $files = $this->legacyFiles($value);

            return $files === null ? null : new SitemapPublication(null, SitemapFiles::fromArray($files));
        }

        $files = $this->payload($pointer['publication_id']);

        return $files === null ? null : new SitemapPublication($pointer['publication_id'], $files);
    }

    public function stagePublication(SitemapFiles $sitemaps): string
    {
        $publicationId = bin2hex(random_bytes(16));
        $manifest = ['format' => 3, 'files' => []];

        foreach ($sitemaps->streams() as $name => $file) {
            $manifest['files'][$name] = [
                'chunks' => (int) ceil($file->size() / self::CHUNK_BYTES),
                'size' => $file->size(),
                'hash' => $file->hash(),
            ];
        }

        // Register before writing and store the manifest first, so the payload of a process
        // killed mid-staging can still be found and removed by pruneAbandonedPublications().
        $this->updateRegistry(static fn (array $registry): array => [...$registry, $publicationId => now()->getTimestamp()]);

        try {
            if (! $this->cache()->forever($this->publicationCacheKey($publicationId), $manifest)) {
                throw new RuntimeException('Failed to stage the sitemap publication.');
            }

            foreach ($sitemaps->streams() as $name => $file) {
                $index = 0;

                foreach ($file->chunks() as $data) {
                    if (! $this->cache()->forever($this->fileChunkKey($publicationId, $name, $index++), $data)) {
                        throw new RuntimeException('Failed to stage a sitemap file chunk.');
                    }
                }

                if ($index !== $manifest['files'][$name]['chunks']) {
                    throw new RuntimeException('A sitemap file changed while it was staged.');
                }
            }
        } catch (Throwable $exception) {
            $this->discardPublication($publicationId);

            throw $exception;
        }

        return $publicationId;
    }

    /**
     * Remove staged publications that a killed process never activated or discarded.
     * The active publication is always kept, so this is safe to run at any time.
     */
    public function pruneAbandonedPublications(): void
    {
        $activeId = $this->storedPointer()['publication_id'] ?? null;
        $cutoff = now()->getTimestamp() - self::ABANDONED_PUBLICATION_SECONDS;

        foreach ($this->registry() as $publicationId => $stagedAt) {
            if ($publicationId !== $activeId && $stagedAt < $cutoff) {
                $this->discardPublication($publicationId);
            }
        }
    }

    /**
     * Switch the cache pointer while the caller holds the snapshot lock at this revision.
     * The database may have been rolled back, so its locked revision takes precedence.
     *
     * @return string|null The previous publication ID.
     */
    public function activatePublication(int $revision, string $publicationId): ?string
    {
        $previousPointer = $this->storedPointer();

        $pointer = ['revision' => $revision, 'publication_id' => $publicationId];

        if (! $this->cache()->forever(self::CACHE_KEY, $pointer)) {
            throw new RuntimeException('Failed to publish the sitemap.');
        }

        return $previousPointer['publication_id'] ?? null;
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

            $key = $this->publicationCacheKey($publicationId);
            $manifest = $this->cache()->getStore()->get($key);

            if (($files = $this->manifest($manifest)) !== null) {
                foreach ($files as $name => $metadata) {
                    for ($index = 0; $index < $metadata['chunks']; $index++) {
                        $this->cache()->forget($this->fileChunkKey($publicationId, $name, $index));
                    }
                }
            }
            $this->cache()->forget($key);
            $this->updateRegistry(static function (array $registry) use ($publicationId): array {
                unset($registry[$publicationId]);

                return $registry;
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @param Closure(array<string, int>): array<string, int> $mutate */
    private function updateRegistry(Closure $mutate): void
    {
        $this->lock(self::REGISTRY_LOCK_KEY)->block(self::RESTORE_LOCK_WAIT_SECONDS, function () use ($mutate): void {
            if (! $this->cache()->forever(self::REGISTRY_KEY, $mutate($this->registry()))) {
                throw new RuntimeException('Failed to record the staged sitemap publications.');
            }
        });
    }

    /** @return array<string, int> Staged publication IDs with the time they were staged. */
    private function registry(): array
    {
        $value = $this->cache()->getStore()->get(self::REGISTRY_KEY);
        $registry = [];

        foreach (is_array($value) ? $value : [] as $publicationId => $stagedAt) {
            if (is_string($publicationId) && preg_match('/\A[a-f0-9]{32}\z/', $publicationId) === 1 && is_int($stagedAt)) {
                $registry[$publicationId] = $stagedAt;
            }
        }

        return $registry;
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
            $store = $this->cache()->getStore();
            $value = $store->get(self::CACHE_KEY);
            $pointer = $this->pointer($value);
            $revision = $this->snapshots->publishedRevision();

            if ($pointer !== null
                && $pointer['revision'] === $revision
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

        $manifest = $store->get($key);

        if (($files = $this->manifest($manifest)) !== null) {
            foreach ($files as $name => $metadata) {
                for ($index = 0; $index < $metadata['chunks']; $index++) {
                    $chunkKey = $this->fileChunkKey($publicationId, $name, $index);
                    $exists = $store instanceof RedisStore
                        ? (bool) $store->connection()->command('exists', [$store->getPrefix().$chunkKey])
                        : is_string($store->get($chunkKey));

                    if (! $exists) {
                        return false;
                    }
                }
            }

            return true;
        }

        return $this->isFileMap($manifest);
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
     */
    private function warm(int $revision, SitemapFiles $sitemaps): ?string
    {
        $publicationId = null;

        try {
            $publicationId = $this->stagePublication($sitemaps);
            $previousPublicationId = null;
            $activated = $this->snapshots->whileRevisionIsCurrent(
                $revision,
                function () use ($revision, $publicationId, &$previousPublicationId): bool {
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

    private function fileChunkKey(string $publicationId, string $filename, int $index): string
    {
        return self::PUBLICATION_CACHE_PREFIX.$publicationId.':'.$filename.':'.$index;
    }

    /** @return array<string, array{chunks: int, size: int, hash: string}>|null */
    private function manifest(mixed $value): ?array
    {
        if (! is_array($value) || ($value['format'] ?? null) !== 3
            || ! is_array($value['files'] ?? null) || ! isset($value['files']['sitemap.xml'])) {
            return null;
        }

        $files = [];
        foreach ($value['files'] as $name => $metadata) {
            if (! is_string($name) || preg_match('/\Asitemap(_\d+)?\.xml\z/', $name) !== 1
                || ! is_array($metadata) || ! is_int($metadata['chunks'] ?? null)
                || ! is_int($metadata['size'] ?? null) || $metadata['size'] < 0
                || $metadata['chunks'] !== (int) ceil($metadata['size'] / self::CHUNK_BYTES)
                || ! is_string($metadata['hash'] ?? null)
                || preg_match('/\A[a-f0-9]{32}\z/', $metadata['hash']) !== 1) {
                return null;
            }
            $files[$name] = ['chunks' => $metadata['chunks'], 'size' => $metadata['size'], 'hash' => $metadata['hash']];
        }

        return $files;
    }

    private function cache(): Repository
    {
        return $this->repository ??= Cache::store(config('laravel-sitemap.cache_store'));
    }
}
