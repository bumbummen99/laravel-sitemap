<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Connection;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;

use function Illuminate\Support\defer;

/** @internal */
class DeferredMediaChanges
{
    /** @var array<array-key, int|string> */
    private array $ids = [];

    public function __construct(private readonly LaravelSitemap $sitemap) {}

    public function add(int|string $id, Connection $connection): void
    {
        $connection->afterCommit(function () use ($id): void {
            if ($this->ids === []) {
                defer($this->flush(...))->always();
            }

            $this->ids[(string) $id] = $id;
        });
    }

    private function flush(): void
    {
        $ids = array_values($this->ids);
        $this->ids = [];

        $this->sitemap->mediaItemsChanged($ids);
    }
}
