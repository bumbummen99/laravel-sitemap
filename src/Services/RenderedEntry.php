<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** @internal Immutable URL records backed by temporary storage, not a PHP array. */
final readonly class RenderedEntry
{
    private function __construct(
        public ?CarbonImmutable $lastModifiedAt,
        private TemporarySitemapStream $records,
        private string $id,
    ) {}

    /** @param iterable<string, string> $fragments */
    public static function fromFragments(?CarbonImmutable $lastModifiedAt, iterable $fragments): self
    {
        $stream = new TemporarySitemapStream;

        foreach ($fragments as $url => $xml) {
            $stream->append(json_encode([$url, $xml], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }
        $stream->seal();

        return new self($lastModifiedAt, $stream, bin2hex(random_bytes(16)));
    }

    public static function fromStorage(?string $lastModifiedAt, StoredEntry $stored, ?string $connection = null): self
    {
        $date = $lastModifiedAt === null ? null : CarbonImmutable::createFromFormat(DATE_ATOM, $lastModifiedAt);

        if ($lastModifiedAt !== null && ! $date instanceof CarbonImmutable) {
            throw new RuntimeException('A stored sitemap entry has an invalid date.');
        }

        $stream = new TemporarySitemapStream;
        $chunks = DB::connection($connection)->table('sitemap_entry_chunks')->useWritePdo()->where('data_id', $stored->id);

        // One primary-key lookup per chunk keeps memory bounded without offset pagination.
        for ($position = 0; $position < $stored->chunks; $position++) {
            $chunk = (clone $chunks)->where('position', $position)->first(['compressed', 'data'])
                ?? throw new RuntimeException('A stored sitemap entry has missing chunks.');

            $stream->append(self::decodeChunk($chunk->data, (bool) $chunk->compressed));
        }

        if ($stream->hash() !== $stored->hash) {
            throw new RuntimeException('A stored sitemap entry has invalid chunks.');
        }
        $stream->seal();

        return new self($date, $stream, $stored->id);
    }

    private static function decodeChunk(string $encoded, bool $compressed): string
    {
        $data = base64_decode($encoded, true);

        if ($data === false) {
            throw new RuntimeException('A stored sitemap chunk has invalid data.');
        }

        if (! $compressed) {
            return $data;
        }

        if (! function_exists('gzdecode')) {
            throw new RuntimeException('Install zlib to read compressed sitemap snapshots.');
        }

        $data = @gzdecode($data, TemporarySitemapStream::CHUNK_BYTES);

        if ($data === false) {
            throw new RuntimeException('A stored sitemap chunk cannot be decompressed.');
        }

        return $data;
    }

    /** @return iterable<string, string> */
    public function fragments(): iterable
    {
        foreach ($this->records->lines() as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($record) || ! is_string($record[0] ?? null) || ! is_string($record[1] ?? null)) {
                throw new RuntimeException('A stored sitemap entry has invalid URL data.');
            }

            yield $record[0] => $record[1];
        }
    }

    /** Write the records as bounded chunks under this entry's fresh ID. */
    public function persist(Connection $connection): StoredEntry
    {
        $position = 0;
        $compression = config('laravel-sitemap.compression', true);

        if (! is_bool($compression)) {
            throw new LogicException('Configure laravel-sitemap.compression as a boolean.');
        }
        $compress = $compression && function_exists('gzencode');

        foreach ($this->records->chunks() as $data) {
            $encoded = $compress ? gzencode($data, 1) : $data;

            if ($encoded === false) {
                throw new RuntimeException('Unable to compress sitemap records.');
            }

            // Base64 keeps binary data portable through every driver's text bindings.
            $connection->table('sitemap_entry_chunks')->insert([
                'data_id' => $this->id, 'position' => $position++,
                'compressed' => $compress, 'data' => base64_encode($encoded),
            ]);
        }

        return new StoredEntry($this->id, $position, $this->records->hash());
    }

    /** Remove chunks persisted by a build that never staged them; nothing else references this ID. */
    public function discard(Connection $connection): void
    {
        $connection->table('sitemap_entry_chunks')->where('data_id', $this->id)->delete();
    }

    /** @return array{last_modified_at: string|null, data: self} */
    public function toStorage(): array
    {
        return ['last_modified_at' => $this->lastModifiedAt?->format(DATE_ATOM), 'data' => $this];
    }
}
