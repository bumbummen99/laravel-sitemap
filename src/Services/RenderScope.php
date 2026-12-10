<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use LogicException;

/** @internal What a build re-renders of one entry: all of it, or only some of its models. */
final readonly class RenderScope
{
    /** @param list<string>|null $keys */
    private function __construct(public ?array $keys) {}

    public static function whole(): self
    {
        return new self(null);
    }

    /** @param list<string> $keys */
    public static function items(array $keys): self
    {
        if ($keys === []) {
            throw new LogicException('An item render scope needs at least one key.');
        }

        return new self($keys);
    }

    public function isWhole(): bool
    {
        return $this->keys === null;
    }
}
