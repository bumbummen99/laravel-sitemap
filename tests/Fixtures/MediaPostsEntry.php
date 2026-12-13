<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use SkyRaptor\LaravelSitemap\ChangeStrategies\EloquentModelChanges;
use SkyRaptor\LaravelSitemap\Entries\EloquentSitemapEntry;

class MediaPostsEntry extends EloquentSitemapEntry
{
    /** @var list<list<string>|null> */
    public static array $rendered = [];

    public function modificationPage(): ?string
    {
        return 'posts';
    }

    public function changeStrategies(): array
    {
        return [new EloquentModelChanges([MediaPost::class])];
    }

    public function urlsByItem(?array $keys = null, ?string $afterKey = null, ?string $untilKey = null): iterable
    {
        self::$rendered[] = $keys;

        return parent::urlsByItem($keys, $afterKey, $untilKey);
    }

    /** @return Builder<MediaPost> */
    protected function query(): Builder
    {
        return MediaPost::query()->with('media');
    }
}
