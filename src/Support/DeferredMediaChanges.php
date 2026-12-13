<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Services\SitemapDependencies;

use function Illuminate\Support\defer;

/** @internal */
class DeferredMediaChanges
{
    /** @var array<class-string<Model>, array<array-key, int|string>> Owner keys whose media changed, per owner class. */
    private array $media = [];

    /** @var array<class-string<Model>, array<array-key, int|string>> Owner keys whose own model changed, per owner class. */
    private array $owners = [];

    private bool $scheduled = false;

    public function __construct(private readonly SitemapDependencies $dependencies) {}

    /** @param  class-string<Model>  $owner */
    public function add(string $owner, int|string $ownerKey, Connection $connection): void
    {
        $connection->afterCommit(function () use ($owner, $ownerKey): void {
            $this->media[$owner][(string) $ownerKey] = $ownerKey;
            $this->schedule();
        });
    }

    /**
     * The regular model listener already records the owner's own keyed changes.
     *
     * @param  class-string<Model>  $owner
     */
    public function addOwner(string $owner, int|string $ownerKey, Connection $connection): void
    {
        $connection->afterCommit(function () use ($owner, $ownerKey): void {
            $this->owners[$owner][(string) $ownerKey] = $ownerKey;
            $this->schedule();
        });
    }

    private function schedule(): void
    {
        if (! $this->scheduled) {
            $this->scheduled = true;
            defer($this->flush(...))->always();
        }
    }

    private function flush(): void
    {
        $media = $this->media;
        $owners = $this->owners;
        $this->media = [];
        $this->owners = [];
        $this->scheduled = false;

        foreach ($media as $owner => $keys) {
            $this->dependencies->recordMediaChanges($owner, array_values($keys));
        }

        foreach ($owners as $owner => $keys) {
            $this->dependencies->recordMediaUserChanges($owner, array_values(array_diff_key($keys, $media[$owner] ?? [])));
        }
    }
}
