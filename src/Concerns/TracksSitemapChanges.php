<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Concerns;

use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

trait TracksSitemapChanges
{
    protected static function bootTracksSitemapChanges(): void
    {
        foreach (['created', 'updated', 'deleted'] as $event) {
            static::registerModelEvent($event, static function (Model $model) use ($event): void {
                // Other operations, such as increment(), can fire these events without a transaction.
                if ($model->getConnection()->transactionLevel() === 0) {
                    return;
                }

                $pages = app(LaravelSitemap::class)->pagesForModel($model, $event);

                SitemapChanges::record($pages, $model->getConnectionName());
            });
        }
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
    }
}
