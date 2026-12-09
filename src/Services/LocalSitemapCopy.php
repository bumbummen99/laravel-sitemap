<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use JsonException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * @internal A per-server copy of published sitemaps, so warm reads fetch only the small cache
 * pointer. Publications are immutable and installed atomically, so no file locking is needed.
 */
class LocalSitemapCopy
{
    private const string FILENAME_PATTERN = '/\Asitemap(_\d+)?\.xml\z/';

    private const string PUBLICATION_PATTERN = '/\A[a-f0-9]{32}\z/';

    private const string HASH_PATTERN = '/\A[a-f0-9]{32}\z/';

    private const string MANIFEST_FILENAME = '.files.json';

    private const int RETAINED_PUBLICATIONS = 2;

    private const int ABANDONED_STAGING_SECONDS = 3600;

    /** @return PublishedFile|null The file, or null when it is unavailable in the local copy. */
    public function read(string $publicationId, string $filename): ?PublishedFile
    {
        $directory = $this->publicationDirectory($publicationId);

        if ($directory === null) {
            return null;
        }

        $files = $this->manifest($directory);

        if (preg_match(self::FILENAME_PATTERN, $filename) === 1) {
            // A stored hash spares warm requests from hashing the whole file for the ETag.
            $stream = TemporarySitemapStream::fromPath($directory.DIRECTORY_SEPARATOR.$filename, $files[$filename] ?? null);

            if ($stream !== null) {
                return new PublishedFile($stream);
            }
        }

        clearstatcache(true, $directory);

        if (! is_dir($directory)) {
            return null;
        }

        return $files !== null && ! array_key_exists($filename, $files)
            ? new PublishedFile(null)
            : null;
    }

    /**
     * Best effort: serving never depends on the local copy.
     *
     * @param  SitemapFiles|array<string, string>  $files
     */
    public function install(string $publicationId, SitemapFiles|array $files): void
    {
        $directory = $this->publicationDirectory($publicationId);

        if ($directory === null) {
            return;
        }

        try {
            $files = $files instanceof SitemapFiles ? $files : SitemapFiles::fromArray($files);
            clearstatcache(true, $directory);

            if (is_dir($directory)) {
                $this->restoreMissingFiles($directory, $files);

                return;
            }

            $root = dirname($directory);

            if (! is_dir($root) && ! @mkdir($root, 0755, true) && ! is_dir($root)) {
                throw new RuntimeException("Unable to create the local sitemap directory [{$root}].");
            }

            $staging = $root.DIRECTORY_SEPARATOR.'.staging-'.bin2hex(random_bytes(8));

            try {
                $this->writeFiles($staging, $files);

                // Readers only ever see complete publications because the directory appears at once.
                if (! @rename($staging, $directory) && ! is_dir($directory)) {
                    throw new RuntimeException("Unable to install the local sitemap copy [{$directory}].");
                }
            } finally {
                $this->deleteDirectory($staging);
            }

            $this->prune($root, $directory);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function writeFiles(string $directory, SitemapFiles $files): void
    {
        if (! @mkdir($directory, 0755)) {
            throw new RuntimeException("Unable to create the local sitemap directory [{$directory}].");
        }

        foreach ($files->streams() as $filename => $stream) {
            if (preg_match(self::FILENAME_PATTERN, $filename) !== 1) {
                throw new RuntimeException('Refusing to store a sitemap file with an unexpected name.');
            }

            $stream->copyTo($directory.DIRECTORY_SEPARATOR.$filename);
        }

        $manifest = json_encode((object) $files->hashes(), JSON_THROW_ON_ERROR);

        if (@file_put_contents($directory.DIRECTORY_SEPARATOR.self::MANIFEST_FILENAME, $manifest) !== strlen($manifest)) {
            throw new RuntimeException('Unable to write the local sitemap file manifest.');
        }
    }

    /** @return array<string, string|null>|null File names with their content hashes, when known. */
    private function manifest(string $directory): ?array
    {
        $contents = @file_get_contents($directory.DIRECTORY_SEPARATOR.self::MANIFEST_FILENAME);

        if ($contents === false) {
            return null;
        }

        try {
            $files = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($files)) {
            return null;
        }

        // Copies installed before hashes were stored list only the file names.
        if (array_is_list($files)) {
            if (array_filter($files, is_string(...)) !== $files) {
                return null;
            }

            $files = array_fill_keys($files, null);
        }

        foreach ($files as $filename => $hash) {
            if (! is_string($filename)
                || preg_match(self::FILENAME_PATTERN, $filename) !== 1
                || ($hash !== null && (! is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1))) {
                return null;
            }
        }

        return $files;
    }

    private function restoreMissingFiles(string $directory, SitemapFiles $files): void
    {
        foreach ($files->streams() as $filename => $stream) {
            if (preg_match(self::FILENAME_PATTERN, $filename) !== 1) {
                throw new RuntimeException('Refusing to store a sitemap file with an unexpected name.');
            }

            $this->writeMissingFile($directory, $filename, $stream);
        }

        $manifest = json_encode((object) $files->hashes(), JSON_THROW_ON_ERROR);
        $this->writeMissingFile($directory, self::MANIFEST_FILENAME, $manifest);
    }

    private function writeMissingFile(string $directory, string $filename, string|TemporarySitemapStream $contents): void
    {
        $path = $directory.DIRECTORY_SEPARATOR.$filename;

        if (is_file($path)) {
            return;
        }

        $temporary = $directory.DIRECTORY_SEPARATOR.'.repair-'.bin2hex(random_bytes(8));

        try {
            if ($contents instanceof TemporarySitemapStream) {
                $contents->copyTo($temporary);
            } elseif (@file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new RuntimeException("Unable to write the local sitemap file [{$filename}].");
            }

            if (! @rename($temporary, $path) && ! is_file($path)) {
                throw new RuntimeException("Unable to restore the local sitemap file [{$filename}].");
            }
        } finally {
            @unlink($temporary);
        }
    }

    /** Keep the newest publications for readers that loaded the previous pointer; remove the rest. */
    private function prune(string $root, string $installed): void
    {
        $publications = [];

        foreach (scandir($root) ?: [] as $name) {
            $path = $root.DIRECTORY_SEPARATOR.$name;

            if (preg_match(self::PUBLICATION_PATTERN, $name) === 1) {
                $publications[$path] = $path === $installed ? PHP_INT_MAX : (int) @filemtime($path);
            } elseif (str_starts_with($name, '.staging-') && (int) @filemtime($path) < time() - self::ABANDONED_STAGING_SECONDS) {
                $this->deleteDirectory($path);
            }
        }

        arsort($publications);

        foreach (array_slice(array_keys($publications), self::RETAINED_PUBLICATIONS) as $path) {
            $this->deleteDirectory($path);
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        // Another process may still read these files; on Windows that blocks deletion until a later prune.
        foreach (scandir($directory) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($directory.DIRECTORY_SEPARATOR.$name);
            }
        }

        @rmdir($directory);
    }

    private function publicationDirectory(string $publicationId): ?string
    {
        $root = $this->root();

        if ($root === null || preg_match(self::PUBLICATION_PATTERN, $publicationId) !== 1) {
            return null;
        }

        return $root.DIRECTORY_SEPARATOR.$publicationId;
    }

    private function root(): ?string
    {
        $configuration = config('laravel-sitemap.local_copy');

        if (! is_array($configuration) || ! is_bool($configuration['enabled'] ?? null)) {
            throw new LogicException('Configure laravel-sitemap.local_copy.enabled as a boolean.');
        }

        if (! $configuration['enabled']) {
            return null;
        }

        $path = $configuration['path'] ?? null;

        if ($path !== null && (! is_string($path) || $path === '')) {
            throw new LogicException('Configure laravel-sitemap.local_copy.path as a directory path or null.');
        }

        // Resolve the default at runtime so a cached configuration cannot pin the build machine's
        // storage path; Vapor, for example, moves storage to /tmp while the application boots.
        return rtrim($path ?? storage_path('framework'.DIRECTORY_SEPARATOR.'sitemap'), '/\\');
    }
}
