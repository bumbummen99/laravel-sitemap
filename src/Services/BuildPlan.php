<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;

/** @internal What one build of the claimed changes still has to render, and what else it changes. */
final readonly class BuildPlan
{
    /**
     * @param  non-empty-array<string, SitemapEntry>  $entries  Every configured entry, by key.
     * @param  array<string, RenderScope>  $pending  What to render of each entry not staged yet, by key.
     * @param  list<string>  $removedEntryKeys  Published entries no longer configured.
     * @param  bool  $relayout  Whether the render options changed, so every URL is placed again.
     * @param  bool  $snapshotChanged  Whether the entries or options differ from the published snapshot.
     * @param  string|null  $changeMarker  The last noted change, read before the changes were claimed.
     */
    public function __construct(
        public ?int $revision,
        public SitemapRenderOptions $options,
        public array $entries,
        public array $pending,
        public array $removedEntryKeys,
        public bool $relayout,
        public bool $snapshotChanged,
        public ?string $changeMarker,
    ) {}

    /** @return list<string> */
    public function entryKeys(): array
    {
        return array_keys($this->entries);
    }

    /** @return list<string> The entries to render as a whole, which render jobs can do in parallel. */
    public function wholeRenders(): array
    {
        return array_keys(array_filter($this->pending, static fn (RenderScope $scope): bool => $scope->isWhole()));
    }
}
