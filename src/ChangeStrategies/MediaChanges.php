<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\ChangeStrategies;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use SkyRaptor\LaravelSitemap\Contracts\ChangeStrategy;

/**
 * Re-renders the whole entry when media of the owner model changes, e.g. a gallery page showing
 * library items. Records showing media are found by MediaUsageIndex implementations instead.
 */
final readonly class MediaChanges implements ChangeStrategy
{
    /**
     * @param  class-string<Model>  $owner
     * @param  (Closure(non-empty-list<int|string>): bool)|null  $usesAny  Whether the entry shows media of any of the given owner keys; null for all of them.
     */
    public function __construct(private string $owner, private ?Closure $usesAny = null)
    {
        self::validateOwner($owner);
    }

    private static function validateOwner(string $owner): void
    {
        if (! is_subclass_of($owner, Model::class)) {
            throw new InvalidArgumentException('A media change strategy owner must be an Eloquent model class.');
        }
    }

    /** The filter is code of the entry, so its source fingerprint already covers it. */
    public function key(): string
    {
        return 'media:'.hash('sha256', $this->owner);
    }

    /** @return class-string<Model> */
    public function owner(): string
    {
        return $this->owner;
    }

    /** @param non-empty-list<int|string> $keys */
    public function usesAny(array $keys): bool
    {
        return $this->usesAny === null || ($this->usesAny)($keys);
    }
}
