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

    public static function fromStorage(?string $lastModifiedAt, string $urlData, ?string $connection = null): self
    {
        $date = $lastModifiedAt === null ? null : CarbonImmutable::createFromFormat(DATE_ATOM, $lastModifiedAt);

        if ($lastModifiedAt !== null && ! $date instanceof CarbonImmutable) {
            throw new RuntimeException('A stored sitemap entry has an invalid date.');
        }

        $manifest = explode(':', $urlData);

        if (count($manifest) !== 4 || $manifest[0] !== 'chunks'
            || ! ctype_digit($manifest[2]) || (int) $manifest[2] < 1
            || preg_match('/\A[a-f0-9]{32}\z/', $manifest[1]) !== 1
            || preg_match('/\A[a-f0-9]{32}\z/', $manifest[3]) !== 1) {
            throw new RuntimeException('A stored sitemap entry has an invalid chunk manifest.');
        }
        [, $id, $count, $hash] = $manifest;
        $stream = new TemporarySitemapStream;
        $expected = 0;

        foreach (DB::connection($connection)->table('sitemap_entry_chunks')->useWritePdo()
            ->where('entry_id', $id)->orderBy('position')->lazy(1) as $chunk) {
            if ((int) $chunk->position !== $expected++) {
                throw new RuntimeException('A stored sitemap entry has missing chunks.');
            }

            $stream->append(self::decodeChunk($chunk->data, (bool) $chunk->compressed));
        }

        if ($expected !== (int) $count || $stream->hash() !== $hash) {
            throw new RuntimeException('A stored sitemap entry has incomplete or invalid chunks.');
        }
        $stream->seal();

        return new self($date, $stream, $id);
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

    /** Persist only while the caller owns the rebuild row lock. */
    public function persist(Connection $connection): string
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

            $connection->table('sitemap_entry_chunks')->upsert([[
                'entry_id' => $this->id, 'position' => $position++,
                'compressed' => $compress, 'data' => base64_encode($encoded),
            ]], ['entry_id', 'position'], ['data', 'compressed']);
        }

        if ($position === 0) {
            $connection->table('sitemap_entry_chunks')->upsert([[
                'entry_id' => $this->id, 'position' => 0, 'compressed' => false, 'data' => '',
            ]], ['entry_id', 'position'], ['data', 'compressed']);
            $position = 1;
        }

        return 'chunks:'.$this->id.':'.$position.':'.$this->records->hash();
    }

    /** Remove chunks persisted by a build that never staged them; nothing else references this ID. */
    public function discard(Connection $connection): void
    {
        $connection->table('sitemap_entry_chunks')->where('entry_id', $this->id)->delete();
    }

    /** @return array{last_modified_at: string|null, url_data: self} */
    public function toStorage(): array
    {
        return ['last_modified_at' => $this->lastModifiedAt?->format(DATE_ATOM), 'url_data' => $this];
    }
}
