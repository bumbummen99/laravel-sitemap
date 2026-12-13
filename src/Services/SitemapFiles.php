<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal The files of a publication: those loaded as disk-backed streams, the others named by hash. */
final class SitemapFiles
{
    /** @var array<string, TemporarySitemapStream> */
    private array $files = [];

    /** @var array<string, array{hash: string, size: int}> Publication files that were not loaded. */
    private array $expected = [];

    /** Name a file of the publication without loading it. */
    public function expect(string $name, string $hash, int $size): void
    {
        $this->expected[$name] = ['hash' => $hash, 'size' => $size];
    }

    public function add(string $name, TemporarySitemapStream $file): void
    {
        $file->seal();
        unset($this->expected[$name]);
        $this->files[$name] = $file;
    }

    public function stream(string $name): ?TemporarySitemapStream
    {
        return $this->files[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->hashes());
    }

    /** @return array<string, string> */
    public function hashes(): array
    {
        return array_map(static fn (array $file): string => $file['hash'], $this->described());
    }

    /** @return array<string, array{hash: string, size: int}> Every file of the publication, loaded or not. */
    public function described(): array
    {
        $files = $this->expected;

        foreach ($this->files as $name => $file) {
            $files[$name] = ['hash' => $file->hash(), 'size' => $file->size()];
        }

        ksort($files);

        return $files;
    }

    /** @return iterable<string, TemporarySitemapStream> */
    public function streams(): iterable
    {
        yield from $this->files;
    }
}
