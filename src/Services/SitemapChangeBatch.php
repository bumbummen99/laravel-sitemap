<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Models\PageModification;

/** @internal The recorded changes one build claimed before reading page versions. */
final readonly class SitemapChangeBatch
{
    /** Bounds the work, memory and duration of one build; a larger backlog spans several builds. */
    public const int MAX_CHANGES = 50_000;

    public const string NONE = 'none';

    /**
     * @param  array<string, array{count: int, changed_at: string}>  $pages
     * @param  array<string, array<string, list<string>>|null>  $items  Changed model keys by page and
     *                                                                  model class, or null when the page changed as a whole.
     */
    private function __construct(
        private string $batch,
        private int $firstId,
        private int $lastId,
        private int $changes,
        public bool $full,
        public array $pages,
        private array $items,
    ) {}

    public static function none(): self
    {
        return new self(self::NONE, 0, 0, 0, false, [], []);
    }

    /**
     * @param  array<string, array{count: int, changed_at: string}>  $pages
     * @param  array<string, array<string, list<string>>|null>  $items
     */
    public static function claimed(string $batch, int $firstId, int $lastId, int $changes, bool $full, array $pages, array $items): self
    {
        return new self($batch, $firstId, $lastId, $changes, $full, $pages, $items);
    }

    public function changes(string $page): bool
    {
        return isset($this->pages[$page]);
    }

    /**
     * The changed keys of the page by model class, or null when a change of the page concerns no
     * particular model, so only re-rendering the whole page reflects it.
     *
     * @return array<string, list<string>>|null
     */
    public function changedModels(string $page): ?array
    {
        return $this->items[$page] ?? null;
    }

    /** Whether this batch took as many changes as one build may, so more are probably waiting. */
    public function isCapped(): bool
    {
        return $this->changes >= self::MAX_CHANGES;
    }

    /** Identifies the claimed rows, so a retried build reuses staged entry results only for them. */
    public function capture(): string
    {
        return $this->batch;
    }

    /**
     * Fold the claimed rows into the page versions and remove them, within the caller's
     * publication transaction. Page versions are unchanged because they count both.
     */
    public function consume(Connection $connection): void
    {
        if ($this->changes === 0) {
            return;
        }

        PageModification::fold($connection, $this->pages);

        $deleted = $connection->table('sitemap_changes')
            ->whereBetween('id', [$this->firstId, $this->lastId])
            ->where('batch', $this->batch)
            ->delete();

        if ($deleted !== $this->changes) {
            throw new RuntimeException('Recorded sitemap changes were consumed by another build.');
        }
    }
}
