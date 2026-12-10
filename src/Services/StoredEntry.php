<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use RuntimeException;

/** @internal Locates a rendered entry's records in sitemap_entry_chunks and verifies them on load. */
final readonly class StoredEntry
{
    public function __construct(
        public string $id,
        public int $chunks,
        public string $hash,
    ) {
        if (preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1 || $chunks < 0 || preg_match('/\A[a-f0-9]{32}\z/', $hash) !== 1) {
            throw new RuntimeException('A stored sitemap entry has an invalid chunk reference.');
        }
    }

    /** Parse the reference columns of an entry result row. */
    public static function fromColumns(mixed $id, mixed $chunks, mixed $hash): self
    {
        if (! is_string($id) || ! is_string($hash) || ! (is_int($chunks) || (is_string($chunks) && ctype_digit($chunks)))) {
            throw new RuntimeException('A stored sitemap entry has an invalid chunk reference.');
        }

        return new self($id, (int) $chunks, $hash);
    }

    /** @return array{data_id: string, data_chunks: int, data_hash: string} */
    public function columns(): array
    {
        return ['data_id' => $this->id, 'data_chunks' => $this->chunks, 'data_hash' => $this->hash];
    }
}
