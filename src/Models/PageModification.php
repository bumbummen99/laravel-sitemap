<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Page versions and dates folded in from consumed changes; pending ones live in SitemapChange.
 *
 * @property Carbon|null $last_modified_at
 */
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
        $folded = self::query()->toBase()->select('last_modified_at as modified_at')->where('page', $page);
        $pending = SitemapChange::query()->toBase()->selectRaw('max(changed_at) as modified_at')->where('page', $page);

        // One statement, so a build folding pending changes meanwhile cannot hide them.
        $modifiedAt = $folded->newQuery()->useWritePdo()->fromSub($folded->unionAll($pending), 'modifications')
            ->max('modified_at');

        return $modifiedAt === null ? null : Carbon::parse((string) $modifiedAt);
    }

    public static function versionFor(string $page): int
    {
        return self::versionsFor([$page])[$page] ?? 0;
    }

    /**
     * Count the recorded changes of each page, omitting pages without any. Every committed change
     * raises the version by one, whether or not a build has folded it in yet.
     *
     * @param  list<string>  $pages
     * @return array<array-key, int>
     */
    public static function versionsFor(array $pages): array
    {
        $versions = [];

        foreach (array_chunk(array_values(array_unique($pages)), self::VERSION_BATCH_SIZE) as $batch) {
            $folded = self::query()->toBase()->select(['page', 'cache_version as page_version'])->whereIn('page', $batch);
            $pending = SitemapChange::query()->toBase()->select('page')->selectRaw('sum(weight) as page_version')
                ->whereIn('page', $batch)->groupBy('page');

            // One statement, so a build folding pending changes meanwhile cannot lower a version.
            $rows = $folded->newQuery()->useWritePdo()->fromSub($folded->unionAll($pending), 'versions')
                ->select('page')->selectRaw('sum(page_version) as page_version')->groupBy('page')
                ->pluck('page_version', 'page');

            foreach ($rows as $page => $version) {
                $versions[$page] = (int) $version;
            }
        }

        return $versions;
    }

    /**
     * Move consumed change counts and dates into the page rows. Only builds write these rows,
     * one at a time, so recording changes never waits for their row locks.
     *
     * @param  array<string, array{count: int, changed_at: string}>  $pages
     */
    public static function fold(Connection $connection, array $pages): void
    {
        foreach (array_chunk(array_keys($pages), self::VERSION_BATCH_SIZE) as $batch) {
            $connection->table('sitemap_page_modifications')->upsert(
                array_map(static fn (string $page): array => ['page' => $page, 'cache_version' => 0], $batch),
                ['page'],
                ['page'],
            );
        }

        foreach ($pages as $page => $change) {
            $row = $connection->table('sitemap_page_modifications')->where('page', $page);
            $row->increment('cache_version', $change['count']);
            $row->where(function (Builder $query) use ($change): void {
                $query->whereNull('last_modified_at')->orWhere('last_modified_at', '<', $change['changed_at']);
            })->update(['last_modified_at' => $change['changed_at']]);
        }
    }
}
