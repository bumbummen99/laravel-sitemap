<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;

class SitemapPostsEntry extends EloquentSitemapEntry
{
    public function modificationPage(): ?string
    {
        return 'posts';
    }

    public function changeStrategies(): array
    {
        return [new EloquentModelChanges([SitemapTestModel::class])];
    }

    /** @return Builder<SitemapTestModel> */
    protected function query(): Builder
    {
        return SitemapTestModel::query()->where('published', true);
    }
}
