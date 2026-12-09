<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SkyRaptor\LaravelSitemap\Services\SitemapChangeBatch;

/**
 * Append-only log of recorded changes. Writers only insert, so concurrent transactions that
 * change the same page never contend on a shared row. Builds fold consumed rows into page versions.
 */
class SitemapChange extends Model
{
    private const int CAPTURE_LIMIT = 10_000;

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
        $rows = self::query()->useWritePdo()->orderBy('id')->limit(self::CAPTURE_LIMIT)
            ->toBase()->get(['id', 'page', 'full', 'changed_at']);
        $ids = [];
        $full = false;
        $pages = [];

        foreach ($rows as $row) {
            $ids[] = (int) $row->id;
            $full = $full || (bool) $row->full;

            if ($row->page !== null) {
                $page = (string) $row->page;
                $changedAt = (string) $row->changed_at;
                $pages[$page] = [
                    'count' => ($pages[$page]['count'] ?? 0) + 1,
                    'changed_at' => max($pages[$page]['changed_at'] ?? $changedAt, $changedAt),
                ];
            }
        }

        return new SitemapChangeBatch($ids, $full, $pages);
    }
}
