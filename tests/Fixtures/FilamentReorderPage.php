<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\Relation;

/** Stands in for a Filament page with a reorderable table, which reorders with a bulk update. */
class FilamentReorderPage
{
    /** @param Relation<SitemapTestModel, SitemapTestModel, mixed>|null $relationship */
    public function __construct(
        public bool $reorderable = true,
        public ?Relation $relationship = null,
        public bool $duplicates = false,
    ) {}

    public function getTable(): self
    {
        return $this;
    }

    public function isReorderable(): bool
    {
        return $this->reorderable;
    }

    /** @return class-string<SitemapTestModel> */
    public function getModel(): string
    {
        return SitemapTestModel::class;
    }

    /** @return Relation<SitemapTestModel, SitemapTestModel, mixed>|null */
    public function getRelationship(): ?Relation
    {
        return $this->relationship;
    }

    public function allowsDuplicates(): bool
    {
        return $this->duplicates;
    }

    /** @param array<int|string> $order */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        SitemapTestModel::query()->whereKey($order)->update(['published' => false]);
    }
}
