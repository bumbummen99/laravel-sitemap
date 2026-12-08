<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Concerns;

trait TracksSitemapChanges
{
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
    }
}
