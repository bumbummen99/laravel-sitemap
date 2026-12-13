<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Illuminate\Database\Eloquent\Model;

/** A dependency on Eloquent model events, recorded as soon as a listed model changes. */
interface EventDrivenStrategy extends ChangeStrategy
{
    /** @return list<class-string<Model>> */
    public function models(): array;

    /** @return list<'created'|'updated'|'deleted'> */
    public function events(): array;

    public function affectsWholeEntry(): bool;

    /**
     * Return model keys to invalidate, or null to invalidate the whole entry.
     *
     * @param  'created'|'updated'|'deleted'  $event
     * @return list<int|string>|null
     */
    public function affectedKeys(Model $model, string $event): ?array;
}
