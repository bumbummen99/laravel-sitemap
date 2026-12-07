<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\SitemapEntry;

class SitemapTestEntry extends SitemapEntry
{
    public const ?string MODIFICATION_PAGE = 'test';

    public const array TRACKED_MODELS = [SitemapTestModel::class];

    public function getUrl(): string
    {
        return 'https://example.test/test';
    }
}
