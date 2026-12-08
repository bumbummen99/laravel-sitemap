<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** @property Carbon|null $last_modified_at */
class PageModification extends Model
{
    private const int VERSION_BATCH_SIZE = 500;

    protected $table = 'sitemap_page_modifications';

    protected $primaryKey = 'page';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['last_modified_at' => 'datetime'];

    public static function lastModifiedAtFor(string $page): ?Carbon
    {
        return self::query()->useWritePdo()->find($page)?->last_modified_at;
    }

    public static function versionFor(string $page): int
    {
        return (int) (self::query()->useWritePdo()->whereKey($page)->value('cache_version') ?? 0);
    }

    /**
     * Return recorded versions keyed by page, omitting pages without a revision.
     *
     * @param  list<string>  $pages
     * @return array<array-key, int>
     */
    public static function versionsFor(array $pages): array
    {
        $versions = [];

        foreach (array_chunk(array_unique($pages), self::VERSION_BATCH_SIZE) as $batch) {
            foreach (self::query()->useWritePdo()->whereIn('page', $batch)->pluck('cache_version', 'page') as $page => $version) {
                $versions[$page] = (int) $version;
            }
        }

        return $versions;
    }

    public static function record(string $page, ?string $connection): void
    {
        $timestamp = Carbon::now()->toDateTimeString();

        self::on($connection)->upsert(
            [['page' => $page, 'last_modified_at' => $timestamp]],
            ['page'],
            ['page'],
        );

        self::on($connection)->whereKey($page)
            ->where(function (Builder $query) use ($timestamp): void {
                $query->whereNull('last_modified_at')->orWhere('last_modified_at', '<', $timestamp);
            })->update(['last_modified_at' => $timestamp]);

        self::on($connection)->whereKey($page)->increment('cache_version');
    }
}
