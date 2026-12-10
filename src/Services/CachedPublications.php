<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * @internal Immutable sitemap payloads in the shared cache: a manifest per publication naming
 * chunked files stored by content hash, so a publication uploads only the files that changed.
 * A registry remembers staged publications, because cache keys cannot be listed: it lets cleanup
 * remove superseded payloads at once and payloads of killed processes after a grace period.
 */
class CachedPublications
{
    private const string KEY_PREFIX = 'sitemap:publication:';

    private const string FILE_KEY_PREFIX = 'sitemap:file:';

    private const string REGISTRY_KEY = 'sitemap:publications';

    private const string REGISTRY_LOCK_KEY = 'sitemap:publications:lock';

    private const int REGISTRY_LOCK_WAIT_SECONDS = 5;

    // Far beyond the lock TTL and job timeout, so only publications of killed processes qualify.
    private const int ABANDONED_SECONDS = 3600;

    public function __construct(private readonly SitemapCacheStore $store) {}

    /**
     * Store the files of a snapshot revision under a new publication ID that no pointer references
     * yet. Files that are only expected must be in the cache already, as part of a publication.
     */
    public function stage(int $revision, SitemapFiles $sitemaps): PublicationId
    {
        $publicationId = PublicationId::forRevision($revision);

        try {
            $this->store($publicationId, $sitemaps);
        } catch (Throwable $exception) {
            $this->discard($publicationId);

            throw $exception;
        }

        return $publicationId;
    }

    /**
     * Store or replace the files of a publication no pointer references yet, e.g. the files a
     * build has assembled so far. Every store renews its registration, so cleanup keeps it.
     */
    public function store(PublicationId $publicationId, SitemapFiles $sitemaps): void
    {
        $manifest = PublicationManifest::describe($sitemaps);
        $cache = $this->store->repository();

        // Register before writing and store the manifest first, so the payload of a process
        // killed mid-staging can still be found and removed by prune().
        $this->updateRegistry(static fn (array $registry): array => [...$registry, $publicationId->value => now()->getTimestamp()]);

        $manifestKey = $this->manifestKey($publicationId);

        if (! $cache->forever($manifestKey, $manifest->toCache()) && $cache->get($manifestKey) !== $manifest->toCache()) {
            throw new RuntimeException('Failed to stage the sitemap publication.');
        }

        foreach ($sitemaps->streams() as $name => $file) {
            $index = 0;

            foreach ($file->chunks() as $data) {
                $key = $this->chunkKey($file->hash(), $index++);

                // Files are content addressed, and some stores (MySQL upserts) report rewriting
                // identical data as a failure.
                if (! $cache->forever($key, $data) && $cache->get($key) !== $data) {
                    throw new RuntimeException('Failed to stage a sitemap file chunk.');
                }
            }

            if ($index !== $manifest->files[$name]['chunks']) {
                throw new RuntimeException('A sitemap file changed while it was staged.');
            }
        }
    }

    /** The verified files, optionally only one of them, or null when part of the publication is missing. */
    public function read(PublicationId $publicationId, ?string $filename = null): ?SitemapFiles
    {
        $cache = $this->store->repository();
        $manifest = PublicationManifest::parse($cache->get($this->manifestKey($publicationId)));

        if ($manifest === null || ! $manifest->isServable()) {
            Log::warning('Ignoring a sitemap publication with a missing or invalid payload.');

            return null;
        }

        $publication = new SitemapFiles;

        foreach ($manifest->files as $name => $metadata) {
            if ($filename !== null && $name !== $filename) {
                $publication->expect($name, $metadata['hash'], $metadata['size']);

                continue;
            }

            $stream = new TemporarySitemapStream;

            for ($index = 0; $index < $metadata['chunks']; $index++) {
                $data = $cache->get($this->chunkKey($metadata['hash'], $index));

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

    /** Whether every chunk of the publication is present, without loading the files. */
    public function isComplete(PublicationId $publicationId): bool
    {
        $store = $this->store->repository()->getStore();
        $manifest = PublicationManifest::parse($store->get($this->manifestKey($publicationId)));

        if ($manifest === null || ! $manifest->isServable()) {
            return false;
        }

        foreach ($manifest->files as $metadata) {
            for ($index = 0; $index < $metadata['chunks']; $index++) {
                $chunkKey = $this->chunkKey($metadata['hash'], $index);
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

    /** Remove the payload; the caller ensures no pointer references it. */
    public function discard(PublicationId $publicationId): void
    {
        $this->forget([$publicationId->value => $publicationId]);
    }

    /**
     * Remove staged publications that can no longer become active: those built from a revision
     * older than the current one, and those a killed process left behind. Never touches the active one.
     */
    public function prune(?PublicationId $active, ?int $currentRevision): void
    {
        $cutoff = now()->getTimestamp() - self::ABANDONED_SECONDS;
        $removed = [];

        foreach ($this->registry() as $value => $stagedAt) {
            $publicationId = new PublicationId($value);

            if (! $publicationId->equals($active) && ($publicationId->revision < ($currentRevision ?? 0) || $stagedAt < $cutoff)) {
                $removed[$value] = $publicationId;
            }
        }

        $this->forget($removed);
    }

    /**
     * Remove the publications with the files that neither the active nor another staged publication names.
     *
     * @param  array<string, PublicationId>  $removed
     */
    private function forget(array $removed): void
    {
        if ($removed === []) {
            return;
        }

        $cache = $this->store->repository();
        $active = $cache->getStore()->get(SitemapSnapshotCache::CACHE_KEY);
        $publications = [...array_keys($this->registry()), ...array_keys($removed), ...(is_string($active) ? [$active] : [])];
        $removedFiles = [];
        $keptFiles = [];

        foreach (array_unique($publications) as $value) {
            $publicationId = PublicationId::parse($value);

            if ($publicationId === null) {
                continue;
            }

            $manifest = PublicationManifest::parse($cache->getStore()->get($this->manifestKey($publicationId)));

            foreach ($manifest === null ? [] : $manifest->files as $metadata) {
                if (isset($removed[$value])) {
                    $removedFiles[$metadata['hash']] = $metadata['chunks'];
                } else {
                    $keptFiles[$metadata['hash']] = true;
                }
            }
        }

        foreach (array_diff_key($removedFiles, $keptFiles) as $hash => $chunks) {
            for ($index = 0; $index < $chunks; $index++) {
                $cache->forget($this->chunkKey((string) $hash, $index));
            }
        }

        foreach ($removed as $publicationId) {
            $cache->forget($this->manifestKey($publicationId));
        }

        $this->updateRegistry(static fn (array $registry): array => array_diff_key($registry, $removed));
    }

    /** @param Closure(array<string, int>): array<string, int> $mutate */
    private function updateRegistry(Closure $mutate): void
    {
        $this->store->lock(self::REGISTRY_LOCK_KEY)->block(self::REGISTRY_LOCK_WAIT_SECONDS, function () use ($mutate): void {
            $registry = $this->registry();
            $updated = $mutate($registry);

            // Database stores on MySQL report rewriting an unchanged value as a failed write.
            if ($updated === $registry) {
                return;
            }

            if (! $this->store->repository()->forever(self::REGISTRY_KEY, $updated)) {
                throw new RuntimeException('Failed to record the staged sitemap publications.');
            }
        });
    }

    /** @return array<string, int> Staged publication IDs with the time they were staged. */
    private function registry(): array
    {
        $value = $this->store->repository()->getStore()->get(self::REGISTRY_KEY);
        $registry = [];

        foreach (is_array($value) ? $value : [] as $publicationId => $stagedAt) {
            if (PublicationId::parse($publicationId) !== null && is_int($stagedAt)) {
                $registry[$publicationId] = $stagedAt;
            }
        }

        return $registry;
    }

    private function manifestKey(PublicationId $publicationId): string
    {
        return self::KEY_PREFIX.$publicationId;
    }

    private function chunkKey(string $hash, int $index): string
    {
        return self::FILE_KEY_PREFIX.$hash.':'.$index;
    }
}
