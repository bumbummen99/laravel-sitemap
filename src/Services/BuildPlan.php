<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;

/**
 * @internal What one build of the claimed changes reuses and what it still has to render.
 *
 * @phpstan-import-type StoredEntryResultRow from SitemapEntryResult
 */
final readonly class BuildPlan
{
    /**
     * @param  non-empty-array<string, SitemapEntry>  $entries  Every configured entry, by key.
     * @param  list<StoredEntryResultRow>  $staged  Results already rendered for these changes.
     * @param  array<string, int>  $outdated  The source version of each entry still to render, by key.
     * @param  string|null  $changeMarker  The last noted change, read before any page version.
     * @param  bool  $current  Whether every staged result was rendered for the page versions read here.
     */
    public function __construct(
        public ?int $revision,
        public int $fullVersion,
        public bool $renderAll,
        public SitemapRenderOptions $options,
        public array $entries,
        public array $staged,
        public array $outdated,
        public ?string $changeMarker,
        private bool $current,
    ) {}

    /** A publication reflects the noted changes only if no staged result predates them. */
    public function reflectsChangeMarker(): bool
    {
        return $this->current;
    }

    /** @return list<string> */
    public function entryKeys(): array
    {
        return array_keys($this->entries);
    }
}
