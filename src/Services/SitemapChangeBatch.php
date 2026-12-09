<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Models\PageModification;

/** @internal The recorded changes one build captured before reading page versions. */
final readonly class SitemapChangeBatch
{
    private const int DELETE_BATCH_SIZE = 500;

    /**
     * @param  list<int>  $ids
     * @param  array<string, array{count: int, changed_at: string}>  $pages
     */
    public function __construct(
        public array $ids,
        public bool $full,
        public array $pages,
    ) {}

    /**
     * Identifies exactly the captured rows, so a retried build reuses staged entry results only
     * when it consumes the same changes. A late commit with a lower ID changes the identity.
     */
    public function capture(): string
    {
        return hash('xxh128', implode(',', $this->ids));
    }

    /**
     * Fold the captured rows into the page versions and remove them, within the caller's
     * publication transaction. Page versions are unchanged because they count both.
     */
    public function consume(Connection $connection): void
    {
        PageModification::fold($connection, $this->pages);
        $deleted = 0;

        foreach (array_chunk($this->ids, self::DELETE_BATCH_SIZE) as $batch) {
            $deleted += $connection->table('sitemap_changes')->whereIn('id', $batch)->delete();
        }

        if ($deleted !== count($this->ids)) {
            throw new RuntimeException('Recorded sitemap changes were consumed by another build.');
        }
    }
}
