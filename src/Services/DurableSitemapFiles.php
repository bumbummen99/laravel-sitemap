<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;

/**
 * @internal The published sitemap files on the configured filesystem disk, which servers read into
 * their local copies at any time without assembling them from the stored URLs, which a build changes
 * in place. The database names them, so a publication switches its files in one transaction.
 *
 * Files are stored once by content hash and kept while the published sitemap or a child sitemap
 * names them: the disk holds exactly the published files and those a build has assembled since.
 */
class DurableSitemapFiles
{
    private const string DIRECTORY = 'sitemap';

    public function __construct(private readonly Factory $filesystems) {}

    /** Store the file unless it is stored already, so unchanged child sitemaps are not uploaded again. */
    public function store(TemporarySitemapStream $file): void
    {
        $disk = $this->disk();
        $path = self::path($file->hash());

        // A process killed while writing leaves a shorter file, which is written again.
        if ($file->size() === 0 || ($disk->exists($path) && $disk->size($path) === $file->size())) {
            return;
        }

        try {
            if (! $disk->writeStream($path, $file->readStream())) {
                throw new RuntimeException("Unable to store the sitemap file [{$path}].");
            }
        } finally {
            $file->seal();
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
            $this->store($file);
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
     * Remove the given files once the caller's transaction commits, unless the published sitemap or a
     * child sitemap still names them, e.g. after a build replaced a child sitemap it had assembled
     * before. A rolled back transaction keeps them.
     *
     * @param  list<string>  $hashes
     */
    public function forget(Connection $connection, array $hashes): void
    {
        $unnamed = [];

        foreach (array_chunk(array_values(array_unique($hashes)), 500) as $batch) {
            $named = $connection->table('sitemap_segments')->whereIn('hash', $batch)->pluck('hash')
                ->merge($connection->table('sitemap_published_files')->whereIn('hash', $batch)->pluck('hash'))
                ->map(strval(...))->all();
            array_push($unnamed, ...array_diff($batch, $named));
        }

        if ($unnamed !== []) {
            $connection->afterCommit(fn (): bool => $this->disk()->delete(array_map(self::path(...), $unnamed)));
        }
    }

    /**
     * The hashes of the published files and child sitemaps that are missing on the disk or cut short,
     * e.g. after restoring a database backup without the disk. Checks every file, so only full
     * rebuilds ask.
     *
     * @return list<string>
     */
    public function lost(Connection $connection): array
    {
        $disk = $this->disk();
        $named = $connection->table('sitemap_published_files')->get(['hash', 'size'])
            ->merge($connection->table('sitemap_segments')->where('hash', '!=', '')->get(['hash', 'size']));
        $lost = [];

        foreach ($named->unique('hash') as $file) {
            $path = self::path((string) $file->hash);

            if (! $disk->exists($path) || $disk->size($path) !== (int) $file->size) {
                $lost[] = (string) $file->hash;
            }
        }

        return $lost;
    }

    /**
     * The published files, verified against their hashes: all of them, or only the requested one
     * while the others are named by hash. Reads no lock: a publication that commits meanwhile may
     * remove a file, which fails verification.
     *
     * @return SitemapFiles|null The files, or null when nothing is published or a file was replaced while it was read.
     */
    public function published(Connection $connection, ?string $filename = null): ?SitemapFiles
    {
        $files = new SitemapFiles;

        foreach ($connection->table('sitemap_published_files')->useWritePdo()->orderBy('name')->get() as $published) {
            $name = (string) $published->name;
            $hash = (string) $published->hash;
            $size = (int) $published->size;

            if ($filename !== null && $name !== $filename) {
                $files->expect($name, $hash, $size);

                continue;
            }

            $file = $this->read($hash, $size);

            if ($file === null) {
                return null;
            }

            $files->add($name, $file);
        }

        return $files->names() === [] ? null : $files;
    }

    private function read(string $hash, int $size): ?TemporarySitemapStream
    {
        $source = $this->disk()->readStream(self::path($hash));

        if ($source === null) {
            return null;
        }

        $stream = new TemporarySitemapStream;

        try {
            while (! feof($source) && $stream->size() <= $size) {
                $data = fread($source, TemporarySitemapStream::CHUNK_BYTES);

                if ($data === false) {
                    return null;
                }

                $stream->append($data);
            }
        } finally {
            fclose($source);
        }

        return $stream->size() === $size && $stream->hash() === $hash ? $stream : null;
    }

    private function disk(): Filesystem
    {
        $disk = config('laravel-sitemap.disk');

        if (! is_string($disk) || $disk === '') {
            throw new LogicException('Configure laravel-sitemap.disk as the name of a filesystem disk.');
        }

        return $this->filesystems->disk($disk);
    }

    private static function path(string $hash): string
    {
        return self::DIRECTORY.'/'.$hash.'.xml';
    }
}
