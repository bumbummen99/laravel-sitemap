<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class SitemapTestEntry extends SitemapEntry
{
    public function modificationPage(): ?string
    {
        return 'test';
    }

    public function changeStrategies(): array
    {
        return [new EloquentModelChanges([SitemapTestModel::class])];
    }

    public function getUrl(): string
    {
        return 'https://example.test/test';
    }
}
