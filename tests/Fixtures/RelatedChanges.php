<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Closure;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Contracts\RelatedChangeStrategy;

final readonly class RelatedChanges implements RelatedChangeStrategy
{
    /**
     * @param  class-string<Model>  $owner
     * @param  (Closure(non-empty-list<int|string>): bool)|null  $usesAny
     */
    public function __construct(private string $owner, private ?Closure $usesAny = null) {}

    public function key(): string
    {
        return 'related:'.hash('sha256', $this->owner);
    }

    public function owner(): string
    {
        return $this->owner;
    }

    public function usesAny(array $keys): bool
    {
        return $this->usesAny === null || ($this->usesAny)($keys);
    }
}
