<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use RuntimeException;

/** @internal Disk-backed buffers keep even many small child sitemaps out of PHP memory. */
final class TemporarySitemapStream
{
    public const int CHUNK_BYTES = 256 * 1024;

    private const string FILENAME_PREFIX = 'sitemap-';

    // Far beyond any build, restore or response, so only files of killed processes qualify.
    private const int ABANDONED_SECONDS = 3600;

    private static ?int $lastPrunedAt = null;

    /** @var resource|null */
    private $stream = null;

    private ?string $temporaryPath = null;

    private int $length = 0;

    private ?string $hash = null;

    /** @param resource|null $stream An existing file handle stays pinned until this object is released. */
    public function __construct(mixed $stream = null)
    {
        if ($stream !== null) {
            $this->stream = $stream;

            return;
        }

        if (self::$lastPrunedAt === null || self::$lastPrunedAt < time() - self::ABANDONED_SECONDS) {
            self::pruneAbandoned();
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.self::FILENAME_PREFIX.bin2hex(random_bytes(16));
        $stream = fopen($path, 'x+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary sitemap stream.');
        }

        $this->temporaryPath = $path;
        $this->stream = $stream;

        if (! chmod($path, 0600)) {
            throw new RuntimeException('Unable to secure a temporary sitemap file.');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }

        if ($this->temporaryPath !== null && is_file($this->temporaryPath) && ! @unlink($this->temporaryPath)) {
            report(new RuntimeException('Unable to remove a temporary sitemap file.'));
        }
    }

    /**
     * Destructors do not run when a worker or Lambda invocation is killed, so remove the files
     * such processes left behind. Stream creation runs this at most hourly per process.
     */
    public static function pruneAbandoned(): void
    {
        self::$lastPrunedAt = time();
        $directory = sys_get_temp_dir();
        $cutoff = time() - self::ABANDONED_SECONDS;

        foreach (scandir($directory) ?: [] as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;

            if (preg_match('/\A'.self::FILENAME_PREFIX.'[a-f0-9]{32}\z/', $name) === 1
                && ($modified = @filemtime($path)) !== false && $modified < $cutoff) {
                @unlink($path);
            }
        }
    }

    public function seal(): void
    {
        if ($this->temporaryPath !== null && is_resource($this->stream)) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    /** @return resource */
    private function handle(): mixed
    {
        if ($this->stream === null && $this->temporaryPath !== null) {
            $stream = fopen($this->temporaryPath, 'r+b');

            if ($stream === false) {
                throw new RuntimeException('Unable to reopen a temporary sitemap file.');
            }
            $this->stream = $stream;
        }

        return $this->stream ?? throw new RuntimeException('A sitemap stream is closed.');
    }

    public function append(string $data): void
    {
        $size = strlen($data);

        $stream = $this->handle();

        if (fseek($stream, 0, SEEK_END) !== 0 || fwrite($stream, $data) !== $size) {
            throw new RuntimeException('Unable to write to a temporary sitemap stream.');
        }

        $this->length += $size;
        $this->hash = null;
    }

    public function contents(): string
    {
        $stream = $this->handle();

        if (! rewind($stream)
            || ($data = stream_get_contents($stream, $this->length)) === false
            || strlen($data) !== $this->length) {
            throw new RuntimeException('Unable to read a temporary sitemap stream.');
        }

        $this->seal();

        return $data;
    }

    /** @param string|null $hash The content hash when already known, so it is not computed again. */
    public static function fromPath(string $path, ?string $hash = null): ?self
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        $file = new self($handle);
        $file->hash = $hash;
        $stat = fstat($handle);

        if ($stat === false) {
            throw new RuntimeException('Unable to inspect a sitemap file.');
        }

        $file->length = $stat['size'];

        return $file;
    }

    public function size(): int
    {
        return $this->length;
    }

    /** @return iterable<string> */
    public function chunks(): iterable
    {
        $stream = $this->handle();

        if (! rewind($stream)) {
            throw new RuntimeException('Unable to rewind a sitemap stream.');
        }

        try {
            while (! feof($stream)) {
                $data = fread($stream, self::CHUNK_BYTES);

                if ($data === false) {
                    throw new RuntimeException('Unable to read a sitemap stream.');
                }

                if ($data !== '') {
                    yield $data;
                }
            }
        } finally {
            $this->seal();
        }
    }

    public function hash(): string
    {
        if ($this->hash !== null) {
            return $this->hash;
        }

        $hash = hash_init('xxh128');

        foreach ($this->chunks() as $chunk) {
            hash_update($hash, $chunk);
        }

        return $this->hash = hash_final($hash);
    }

    /**
     * The rewound underlying handle, e.g. to upload it; this object keeps owning it.
     *
     * @return resource
     */
    public function readStream(): mixed
    {
        $stream = $this->handle();

        if (! rewind($stream)) {
            throw new RuntimeException('Unable to rewind a sitemap stream.');
        }

        return $stream;
    }

    public function copyTo(string $path): void
    {
        $target = @fopen($path, 'wb');

        if ($target === false) {
            throw new RuntimeException("Unable to write the sitemap file [{$path}].");
        }

        try {
            foreach ($this->chunks() as $chunk) {
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("Unable to write the sitemap file [{$path}].");
                }
            }
        } finally {
            fclose($target);
        }
    }

    public function send(): void
    {
        foreach ($this->chunks() as $chunk) {
            echo $chunk;
        }
    }

    /** @return iterable<string> */
    public function lines(): iterable
    {
        $stream = $this->handle();

        if (! rewind($stream)) {
            throw new RuntimeException('Unable to rewind a sitemap stream.');
        }

        try {
            while (($line = fgets($stream)) !== false) {
                yield $line;
            }

            if (! feof($stream)) {
                throw new RuntimeException('Unable to read sitemap records.');
            }
        } finally {
            $this->seal();
        }
    }
}
