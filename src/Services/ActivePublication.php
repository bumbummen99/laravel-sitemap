<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

/** @internal The publication readers are pointed at, and whether a newer one is on its way. */
final readonly class ActivePublication
{
    public function __construct(
        public PublicationId $id,
        public bool $updatePending,
    ) {}
}
