<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class SitemapTestEntry extends SitemapEntry
{
    public function modificationPage(): ?string
    {
        return 'test';
    }

    /** @return list<class-string<SitemapTestModel>> */
    public function trackedModels(): array
    {
        return [SitemapTestModel::class];
    }

    public function getUrl(): string
    {
        return 'https://example.test/test';
    }
}
