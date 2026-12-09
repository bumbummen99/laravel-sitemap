<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use RuntimeException;

/** @internal Large buffers spill to the system temporary directory. */
final class TemporarySitemapStream
{
    /** @var resource */
    private $stream;

    private int $length = 0;

    public function __construct()
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary sitemap stream.');
        }

        $this->stream = $stream;
    }

    public function append(string $data): void
    {
        $size = strlen($data);

        if (fwrite($this->stream, $data) !== $size) {
            throw new RuntimeException('Unable to write to a temporary sitemap stream.');
        }

        $this->length += $size;
    }

    public function contents(): string
    {
        if (! rewind($this->stream)
            || ($data = stream_get_contents($this->stream, $this->length)) === false
            || strlen($data) !== $this->length) {
            throw new RuntimeException('Unable to read a temporary sitemap stream.');
        }

        return $data;
    }
}
