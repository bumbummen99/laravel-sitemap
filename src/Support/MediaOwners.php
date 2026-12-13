<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @internal The configured `media_owner` models. */
final readonly class MediaOwners
{
    /** @param list<class-string<Model>> $owners */
    private function __construct(public array $owners) {}

    public static function fromConfiguration(): self
    {
        $owners = config('laravel-sitemap.media_owner');
        $owners = is_string($owners) ? [$owners] : ($owners ?? []);

        if (! is_array($owners) || ! array_is_list($owners)) {
            throw new LogicException('The sitemap media owner must be a model class or a list of model classes.');
        }

        foreach ($owners as $owner) {
            if (! is_string($owner) || ! is_subclass_of($owner, Model::class)) {
                throw new LogicException('Invalid sitemap media owner: every owner must be an Eloquent model class.');
            }
        }

        return new self(array_values(array_unique($owners)));
    }

    /** @return class-string<Model> */
    public function single(): string
    {
        return count($this->owners) === 1
            ? $this->owners[0]
            : throw new LogicException('Configure exactly one media owner, or call ownerMediaChanged() with the owner class.');
    }
}
