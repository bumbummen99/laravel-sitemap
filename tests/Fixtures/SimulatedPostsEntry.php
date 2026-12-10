<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Closure;

/** Posts that let a simulation interleave other processes after a build has read them. */
class SimulatedPostsEntry extends SitemapPostsEntry
{
    /** @param Closure(): void $duringBuild */
    public function __construct(private readonly Closure $duringBuild) {}

    public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
    {
        yield from parent::urlsByItem($keys, $afterKey, $untilKey);

        ($this->duringBuild)();
    }
}
