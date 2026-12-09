<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use ArrayAccess;
use Countable;
use IteratorAggregate;
use LogicException;
use Traversable;

/**
 * @internal Disk-backed publication. String access is reserved for explicit materialization.
 *
 * @implements ArrayAccess<string, string>
 * @implements IteratorAggregate<string, string>
 */
final class SitemapFiles implements ArrayAccess, Countable, IteratorAggregate
{
    /** @var array<string, TemporarySitemapStream> */
    private array $files = [];

    /** @var list<string> */
    private array $names = [];

    /** @param list<string> $names */
    public function expectNames(array $names): void
    {
        $this->names = $names;
    }

    /** @param array<string, string> $files */
    public static function fromArray(array $files): self
    {
        $publication = new self;

        foreach ($files as $name => $xml) {
            $stream = new TemporarySitemapStream;
            $stream->append($xml);
            $publication->add($name, $stream);
        }

        return $publication;
    }

    public function add(string $name, TemporarySitemapStream $file): void
    {
        $file->seal();
        $this->files[$name] = $file;
    }

    public function stream(string $name): ?TemporarySitemapStream
    {
        return $this->files[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_values(array_unique([...$this->names, ...array_keys($this->files)]));
    }

    /** @return iterable<string, TemporarySitemapStream> */
    public function streams(): iterable
    {
        yield from $this->files;
    }

    public function count(): int
    {
        return count($this->files);
    }

    public function getIterator(): Traversable
    {
        foreach ($this->files as $name => $file) {
            yield $name => $file->contents();
        }
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->files[$offset]);
    }

    public function offsetGet(mixed $offset): string
    {
        return ($this->files[$offset] ?? throw new LogicException('Unknown sitemap file.'))->contents();
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Use add() to add a sitemap stream.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Sitemap files cannot be removed.');
    }
}
