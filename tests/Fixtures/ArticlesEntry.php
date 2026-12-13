<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;

class ArticlesEntry extends EloquentSitemapEntry
{
    /** @var list<list<string>|null> */
    public static array $rendered = [];

    public function modificationPage(): ?string
    {
        return 'articles';
    }

    public function changeStrategies(): array
    {
        return [new EloquentModelChanges([Article::class])];
    }

    public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
    {
        self::$rendered[] = $keys;

        return parent::urlsByItem($keys, $afterKey, $untilKey);
    }

    /** @return Builder<Article> */
    protected function query(): Builder
    {
        return Article::query();
    }
}
