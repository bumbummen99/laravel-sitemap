<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/**
 * @internal A leased part of an outdated entry: its models after and up to the given keys (or
 * build key IDs when the build renders only some models), unbounded where null.
 */
final readonly class RenderChunk
{
    public function __construct(
        public int $id,
        public string $entryKey,
        // Whether the build renders the entry as a whole, rather than some of its models.
        public bool $whole,
        public ?string $afterKey,
        public ?string $untilKey,
    ) {}
}
