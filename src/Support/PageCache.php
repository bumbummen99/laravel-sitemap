<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Models\PageModification;

class PageCache
{
    /**
     * @template TValue
     *
     * @param  list<string>  $tags
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public static function remember(string $page, string $key, array $tags, Closure $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $callback();
        }

        return Cache::tags($tags)->remember(self::key($page, $key), now()->addDay(), $callback);
    }

    public static function key(string $page, string $key): string
    {
        $identity = hash('sha256', serialize([$page, $key]));
        $version = PageModification::versionFor($page);

        return "sitemap:page:{$identity}:{$version}";
    }
}
