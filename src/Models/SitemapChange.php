<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Services\SitemapChangeBatch;

/**
 * Append-only log of recorded changes. Writers only insert, so concurrent transactions that
 * change the same page never contend on a shared row. Builds claim pending rows as a batch and
 * fold it into page versions when they publish.
 */
class SitemapChange extends Model
{
    // Claims run as short statements over bounded ID ranges, so writers never wait long on them.
    private const int CLAIM_RANGE = 10_000;

    private const int INSERT_BATCH_SIZE = 1000;

    public $timestamps = false;

    /**
     * @param  list<string>  $pages
     * @param  class-string<Model>|null  $model  The changed model, so builds re-render only its URLs.
     * @param  list<string>  $keys  The changed model's keys.
     */
    public static function record(string $connection, array $pages, bool $full, ?string $model = null, array $keys = []): void
    {
        $changedAt = Carbon::now()->toDateTimeString();
        $items = $model === null || $keys === [] ? [[null, null]] : array_map(
            static fn (string $key): array => [$model, $key],
            array_values(array_unique($keys)),
        );
        $rows = [];

        foreach ($pages === [] ? [null] : array_values(array_unique($pages)) as $page) {
            foreach ($items as [$itemModel, $key]) {
                $rows[] = ['page' => $page, 'model' => $itemModel, 'model_key' => $key, 'full' => $full, 'changed_at' => $changedAt];
            }
        }

        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            self::on($connection)->insert($batch);
        }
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
     * The batch the next build consumes: the one a failed build claimed, so its retry reuses the
     * staged results, or else the oldest committed changes, at most one build's worth. Hold the
     * generation lock.
     */
    public static function capture(): SitemapChangeBatch
    {
        return self::claimedBatch() ?? self::claim();
    }

    /** The batch a build claimed, so the build consumes exactly it when it publishes. */
    public static function claimed(string $batch): SitemapChangeBatch
    {
        return $batch === SitemapChangeBatch::NONE
            ? SitemapChangeBatch::none()
            : self::claimedBatch($batch) ?? throw new RuntimeException('The claimed sitemap changes were consumed by another build.');
    }

    private static function claimedBatch(?string $batch = null): ?SitemapChangeBatch
    {
        $claimed = self::query()->toBase()->useWritePdo()
            ->when($batch === null, static fn (QueryBuilder $query): QueryBuilder => $query->whereNotNull('batch'), static fn (QueryBuilder $query): QueryBuilder => $query->where('batch', $batch))
            ->select('batch')->selectRaw('min(id) as first_id, max(id) as last_id')
            ->groupBy('batch')->first();

        return $claimed === null ? null : self::aggregate((string) $claimed->batch, (int) $claimed->first_id, (int) $claimed->last_id);
    }

    /**
     * IDs are assigned before commit, so a change with a lower ID can commit later. Claiming marks
     * exactly the rows this build reads; a late commit stays unclaimed for the next build.
     */
    private static function claim(): SitemapChangeBatch
    {
        $batch = bin2hex(random_bytes(16));
        $firstId = null;
        $lastId = 0;
        $claimed = 0;

        while ($claimed < SitemapChangeBatch::MAX_CHANGES) {
            // The next unclaimed rows by primary key, so every step claims a short, dense range.
            $range = self::query()->toBase()->newQuery()->useWritePdo()
                ->fromSub(
                    self::query()->toBase()->select('id')->whereNull('batch')->where('id', '>', $lastId)
                        ->orderBy('id')->limit(min(self::CLAIM_RANGE, SitemapChangeBatch::MAX_CHANGES - $claimed)),
                    'pending',
                )
                ->selectRaw('min(id) as first_id, max(id) as last_id')
                ->first();

            if ($range?->first_id === null) {
                break;
            }

            $claimed += self::query()->toBase()->whereNull('batch')
                ->whereBetween('id', [(int) $range->first_id, (int) $range->last_id])
                ->update(['batch' => $batch]);
            $firstId ??= (int) $range->first_id;
            $lastId = (int) $range->last_id;
        }

        return $firstId === null ? SitemapChangeBatch::none() : self::aggregate($batch, $firstId, $lastId);
    }

    /** Sum the batch per page in SQL, so memory grows with the pages changed, not the changes. */
    private static function aggregate(string $batch, int $firstId, int $lastId): SitemapChangeBatch
    {
        $rows = self::query()->toBase()->useWritePdo()
            ->whereBetween('id', [$firstId, $lastId])->where('batch', $batch)
            ->select(['page', 'full'])->selectRaw('count(*) as changes, max(changed_at) as changed_at')
            ->groupBy(['page', 'full'])->get();

        $changes = 0;
        $isFull = false;
        $pages = [];

        foreach ($rows as $row) {
            $changes += (int) $row->changes;
            $isFull = $isFull || (bool) $row->full;

            if ($row->page !== null) {
                $page = (string) $row->page;
                $pages[$page] = [
                    'count' => ($pages[$page]['count'] ?? 0) + (int) $row->changes,
                    'changed_at' => max($pages[$page]['changed_at'] ?? '', (string) $row->changed_at),
                ];
            }
        }

        return SitemapChangeBatch::claimed($batch, $firstId, $lastId, $changes, $isFull, $pages, self::changedItems($batch, $firstId, $lastId));
    }

    /**
     * The distinct models changed per page, bounded by the batch size. A page change without a
     * model, such as a settings change, maps to null.
     *
     * @return array<string, array<string, list<string>>|null>
     */
    private static function changedItems(string $batch, int $firstId, int $lastId): array
    {
        $rows = self::query()->toBase()->useWritePdo()
            ->whereBetween('id', [$firstId, $lastId])->where('batch', $batch)->whereNotNull('page')
            ->distinct()->get(['page', 'model', 'model_key']);
        $items = [];

        foreach ($rows as $row) {
            $page = (string) $row->page;

            if ($row->model === null || $row->model_key === null) {
                $items[$page] = null;
            } elseif (! array_key_exists($page, $items) || $items[$page] !== null) {
                $items[$page][(string) $row->model][] = (string) $row->model_key;
            }
        }

        return $items;
    }
}
