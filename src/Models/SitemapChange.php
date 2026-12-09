<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Services\SitemapChangeBatch;

/**
 * Append-only log of recorded changes. Writers only insert, so concurrent transactions that
 * change the same page never contend on a shared row. Builds fold consumed rows into page versions.
 */
class SitemapChange extends Model
{
    private const int CAPTURE_LIMIT = 10_000;

    // Compaction only starts once a backlog builds up, and handles a bounded amount per run.
    private const int COMPACT_THRESHOLD = 1_000;

    private const int COMPACT_WINDOWS = 20;

    private const int DELETE_BATCH_SIZE = 500;

    public $timestamps = false;

    /** @param list<string> $pages */
    public static function record(string $connection, array $pages, bool $full): void
    {
        $changedAt = Carbon::now()->toDateTimeString();
        $rows = array_map(
            static fn (?string $page): array => ['page' => $page, 'full' => $full, 'changed_at' => $changedAt],
            $pages === [] ? [null] : array_values(array_unique($pages)),
        );

        self::on($connection)->insert($rows);
    }

    public static function hasPending(): bool
    {
        return self::query()->useWritePdo()->exists();
    }

    /** @return array{pending: bool, revision: int|null} Both read in one query. */
    public static function requestState(): array
    {
        $state = self::query()->toBase()->newQuery()->useWritePdo()
            ->selectSub(self::query()->toBase()->selectRaw('1')->limit(1), 'pending')
            ->selectSub(SitemapSnapshot::query()->toBase()->select('revision')->where('id', SitemapSnapshot::ID), 'revision')
            ->first();

        return [
            'pending' => $state?->pending !== null,
            'revision' => $state?->revision === null ? null : (int) $state->revision,
        ];
    }

    /**
     * The committed changes a build will consume. IDs are assigned before commit, so a change with
     * a lower ID can still commit later; the build therefore consumes exactly these rows.
     */
    public static function capture(): SitemapChangeBatch
    {
        $rows = self::pendingRows(self::query()->toBase());

        // A requested full rebuild must not wait behind a backlog of page changes.
        if (count($rows) === self::CAPTURE_LIMIT) {
            $rows = [...$rows, ...self::pendingRows(self::query()->toBase()->where('full', true)->where('id', '>', end($rows)['id']))];
        }

        $ids = [];
        $full = false;
        $pages = [];

        foreach ($rows as $row) {
            $ids[] = $row['id'];
            $full = $full || $row['full'];

            if ($row['page'] !== null) {
                $page = $row['page'];
                $pages[$page] = [
                    'count' => ($pages[$page]['count'] ?? 0) + $row['weight'],
                    'changed_at' => max($pages[$page]['changed_at'] ?? $row['changed_at'], $row['changed_at']),
                ];
            }
        }

        return new SitemapChangeBatch($ids, $full, $pages);
    }

    /**
     * Merge pending rows of the same page into one, so page-version reads stay cheap while builds
     * are stalled. Versions are unchanged because rows carry their weight. Hold the generation
     * lock: a build that captured merged rows would fail to consume them.
     */
    public static function compact(Connection $connection): void
    {
        if ($connection->table('sitemap_changes')->useWritePdo()->offset(self::COMPACT_THRESHOLD)->limit(1)->value('id') === null) {
            return;
        }

        $after = 0;

        for ($window = 0; $window < self::COMPACT_WINDOWS; $window++) {
            $rows = self::pendingRows($connection->table('sitemap_changes')->where('id', '>', $after));
            $groups = [];

            foreach ($rows as $row) {
                $groups[($row['full'] ? 'full:' : 'page:').$row['page']][] = $row;
            }

            foreach ($groups as $group) {
                if (count($group) > 1) {
                    $connection->transaction(static function () use ($connection, $group): void {
                        $ids = array_column($group, 'id');
                        $deleted = 0;

                        foreach (array_chunk($ids, self::DELETE_BATCH_SIZE) as $batch) {
                            $deleted += $connection->table('sitemap_changes')->whereIn('id', $batch)->delete();
                        }

                        if ($deleted !== count($ids)) {
                            throw new RuntimeException('Recorded sitemap changes were consumed while compacting them.');
                        }

                        $connection->table('sitemap_changes')->insert([
                            'page' => $group[0]['page'],
                            'full' => $group[0]['full'],
                            'weight' => array_sum(array_column($group, 'weight')),
                            'changed_at' => max(array_column($group, 'changed_at')),
                        ]);
                    });
                }
            }

            if (count($rows) < self::CAPTURE_LIMIT) {
                return;
            }

            $after = end($rows)['id'];
        }
    }

    /** @return list<array{id: int, page: string|null, full: bool, weight: int, changed_at: string}> */
    private static function pendingRows(Builder $query): array
    {
        $rows = [];

        foreach ($query->useWritePdo()->orderBy('id')->limit(self::CAPTURE_LIMIT)
            ->get(['id', 'page', 'full', 'weight', 'changed_at']) as $row) {
            $rows[] = [
                'id' => (int) $row->id,
                'page' => $row->page === null ? null : (string) $row->page,
                'full' => (bool) $row->full,
                'weight' => (int) $row->weight,
                'changed_at' => (string) $row->changed_at,
            ];
        }

        return $rows;
    }
}
