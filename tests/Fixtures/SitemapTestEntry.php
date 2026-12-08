<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class SitemapTestEntry extends SitemapEntry
{
    public const ?string MODIFICATION_PAGE = 'test';

    public const array TRACKED_MODELS = [SitemapTestModel::class];

    public function getUrl(): string
    {
        return 'https://example.test/test';
    }
}
