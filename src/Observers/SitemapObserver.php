<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Observers;

use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;

class SitemapObserver
{
    public function saved(Model $model): void
    {
        if ($model->wasRecentlyCreated || $model->wasChanged()) {
            $this->record($model, 'saved');
        }
    }

    public function deleted(Model $model): void
    {
        $this->record($model, 'deleted');
    }

    private function record(Model $model, string $event): void
    {
        $pages = app(LaravelSitemap::class)->pagesForModel($model, $event);

        if ($pages !== []) {
            SitemapChanges::record($pages, $model->getConnectionName());
        }
    }
}
