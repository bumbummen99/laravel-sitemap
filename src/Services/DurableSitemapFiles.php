<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * @internal The published sitemap in the database, so a lost cache is restored at any time without
 * assembling it from the stored URLs, which a build changes in place.
 *
 * Files are stored once by content hash and kept while the published sitemap or a child sitemap
 * names them: the store holds exactly the published files and those a build has assembled since.
 */
class DurableSitemapFiles
{
    /**
     * Store the file within the caller's transaction unless it is stored already. Unchanged child
     * sitemaps are not uploaded again.
     */
    public function store(Connection $connection, TemporarySitemapStream $file): void
    {
        $hash = $file->hash();

        if ($file->size() === 0 || $connection->table('sitemap_file_chunks')->where('hash', $hash)->exists()) {
            return;
        }

        $chunk = 0;

        // One chunk per statement keeps every query far below packet size limits.
        foreach ($file->chunks() as $data) {
            $connection->table('sitemap_file_chunks')->insert(['hash' => $hash, 'chunk' => $chunk++, 'data' => base64_encode($data)]);
        }
    }

    /**
     * Name the files of the published sitemap within the caller's transaction, after its snapshot is
     * locked, and remove the files nothing names anymore. Every loaded file is stored first; the
     * others are child sitemaps a build stored when it assembled them.
     */
    public function publish(Connection $connection, SitemapFiles $files): void
    {
        foreach ($files->streams() as $file) {
            $this->store($connection, $file);
        }

        $published = $files->described();
        $replaced = $connection->table('sitemap_published_files')->pluck('hash', 'name')->map(strval(...))->all();
        $connection->table('sitemap_published_files')->whereNotIn('name', array_keys($published))->delete();

        foreach ($published as $name => $file) {
            if (($replaced[$name] ?? null) !== $file['hash']) {
                $connection->table('sitemap_published_files')->upsert([['name' => $name, ...$file]], ['name'], ['hash', 'size']);
            }
        }

        $this->forget($connection, array_values(array_diff($replaced, array_column($published, 'hash'))));
    }

    /**
     * Remove the given files within the caller's transaction unless the published sitemap or a child
     * sitemap still names them, e.g. after a build replaced a child sitemap it had assembled before.
     *
     * @param  list<string>  $hashes
     */
    public function forget(Connection $connection, array $hashes): void
    {
        foreach (array_chunk(array_unique($hashes), 500) as $batch) {
            $connection->table('sitemap_file_chunks')
                ->whereIn('hash', $batch)
                ->whereNotIn('hash', static fn (Builder $query): Builder => $query->select('hash')->from('sitemap_segments'))
                ->whereNotIn('hash', static fn (Builder $query): Builder => $query->select('hash')->from('sitemap_published_files'))
                ->delete();
        }
    }

    /**
     * The published files, verified against their hashes. Reads no lock: a publication that
     * commits meanwhile may remove a file, which fails verification.
     *
     * @return SitemapFiles|null The files, or null when one was replaced while it was read.
     */
    public function published(Connection $connection): ?SitemapFiles
    {
        $files = new SitemapFiles;

        foreach ($connection->table('sitemap_published_files')->useWritePdo()->orderBy('name')->get() as $published) {
            $file = $this->read($connection, (string) $published->hash, (int) $published->size);

            if ($file === null) {
                return null;
            }

            $files->add((string) $published->name, $file);
        }

        return $files->count() === 0 ? null : $files;
    }

    private function read(Connection $connection, string $hash, int $size): ?TemporarySitemapStream
    {
        $stream = new TemporarySitemapStream;
        $chunk = 0;

        do {
            $data = $connection->table('sitemap_file_chunks')->useWritePdo()
                ->where('hash', $hash)->where('chunk', $chunk++)->value('data');

            if (is_string($data)) {
                $stream->append((string) base64_decode($data, true));
            }
        } while (is_string($data) && $stream->size() < $size);

        return $stream->size() === $size && $stream->hash() === $hash ? $stream : null;
    }
}
