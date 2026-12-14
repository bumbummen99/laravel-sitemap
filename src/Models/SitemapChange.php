<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Services\SitemapChangeBatch;

/**
 * Append-only log of recorded changes. Writers only insert, so concurrent transactions that
 * change the same page never contend on a shared row. Builds claim pending rows as a batch,
 * together with the pending rows they supersede, and fold it into page versions when they publish.
 */
class SitemapChange extends Model
{
    // Claims run as short statements over bounded ID ranges, so writers never wait long on them.
    private const int CLAIM_RANGE = 10_000;

    private const int INSERT_BATCH_SIZE = 1000;

    private const int CLAIM_KEYS = 1000;

    // Bounds the rows one publication deletes; later duplicates wait for the next build.
    private const int MAX_SUPERSEDED = 250_000;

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

    /**
     * Request re-rendering entries without changing any page date: those a deployment outdates,
     * and the given entries as a whole.
     *
     * @param  list<string>  $entryKeys
     */
    public static function recordRebuild(string $connection, bool $deployment, array $entryKeys = []): void
    {
        $changedAt = Carbon::now()->toDateTimeString();
        $rows = array_map(
            static fn (string $entryKey): array => ['entry_key' => $entryKey, 'deployment' => false, 'full' => false, 'changed_at' => $changedAt],
            array_values(array_unique($entryKeys)),
        );

        if ($deployment) {
            $rows[] = ['entry_key' => null, 'deployment' => true, 'full' => false, 'changed_at' => $changedAt];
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
        $batch ??= self::query()->toBase()->useWritePdo()->whereNotNull('batch')->value('batch');

        if ($batch === null) {
            return null;
        }

        $claimed = self::aggregate((string) $batch);

        return $claimed->isEmpty() ? null : $claimed;
    }

    /**
     * Claim the oldest committed changes, at most one build's worth, and every pending change they
     * supersede. IDs are assigned before commit, so a change with a lower ID can commit later;
     * claiming marks exactly the rows this build reads, and a late commit stays for the next build.
     */
    private static function claim(): SitemapChangeBatch
    {
        $batch = bin2hex(random_bytes(16));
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
            $lastId = (int) $range->last_id;
        }

        if ($claimed === 0) {
            return SitemapChangeBatch::none();
        }

        self::claimSuperseded($batch);

        return self::aggregate($batch);
    }

    /**
     * Claim the committed pending changes that the claimed ones supersede: later changes of the
     * same models, of pages the build re-renders as a whole, or of anything for a full rebuild.
     * The build renders after claiming them, so it reflects them too, and folds them into the page
     * versions when it publishes. Repeated writes therefore never pile up in the log.
     */
    private static function claimSuperseded(string $batch): void
    {
        $budget = self::MAX_SUPERSEDED;
        $claimed = static fn (): QueryBuilder => self::query()->toBase()->useWritePdo()->where('batch', $batch);

        if ($claimed()->where('full', true)->exists()) {
            self::claimPending($batch, static fn (QueryBuilder $query): QueryBuilder => $query, $budget);

            return;
        }

        $wholePages = self::wholePages($batch);

        foreach ($wholePages as $page) {
            self::claimPending($batch, static fn (QueryBuilder $query): QueryBuilder => $query->where('page', $page), $budget);
        }

        foreach (self::changedItems($batch, $wholePages) as $page => $models) {
            foreach ($models as $model => $keys) {
                foreach (array_chunk($keys, self::CLAIM_KEYS) as $chunk) {
                    self::claimPending($batch, static fn (QueryBuilder $query): QueryBuilder => $query
                        ->where('page', $page)->where('model', $model)->whereIn('model_key', $chunk), $budget);
                }
            }
        }
    }

    /**
     * Claim the pending changes in the scope, in bounded statements, until the budget is spent.
     *
     * @param  Closure(QueryBuilder): QueryBuilder  $scope
     */
    private static function claimPending(string $batch, Closure $scope, int &$budget): void
    {
        while ($budget > 0) {
            $limit = min(self::CLAIM_RANGE, $budget);
            $ids = $scope(self::query()->toBase()->useWritePdo()->whereNull('batch'))->limit($limit)->pluck('id')->all();

            if ($ids === []) {
                return;
            }

            $budget -= self::query()->toBase()->whereIn('id', $ids)->whereNull('batch')->update(['batch' => $batch]);

            if (count($ids) < $limit) {
                return;
            }
        }
    }

    /** Sum the batch per page in SQL, so memory grows with the pages changed, not the changes. */
    private static function aggregate(string $batch): SitemapChangeBatch
    {
        $rows = self::query()->toBase()->useWritePdo()->where('batch', $batch)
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

        $items = [];
        $deployment = false;
        $entryKeys = [];

        if (! $isFull) {
            $wholePages = self::wholePages($batch);
            $items = array_fill_keys($wholePages, null) + self::changedItems($batch, $wholePages);
            $deployment = self::query()->toBase()->useWritePdo()->where('batch', $batch)->where('deployment', true)->exists();
            $entryKeys = array_values(array_map(strval(...), self::query()->toBase()->useWritePdo()->where('batch', $batch)
                ->whereNotNull('entry_key')->distinct()->pluck('entry_key')->all()));
        }

        return SitemapChangeBatch::claimed($batch, $changes, $isFull, $pages, $items, $deployment, $entryKeys);
    }

    /**
     * The pages the batch changed without naming a model, such as a dependency change.
     *
     * @return list<string>
     */
    private static function wholePages(string $batch): array
    {
        return array_values(array_map(strval(...), self::query()->toBase()->useWritePdo()->where('batch', $batch)
            ->whereNotNull('page')->whereNull('model_key')->distinct()->pluck('page')->all()));
    }

    /**
     * The distinct models the batch changed per page and model class, apart from the given pages.
     * Superseded changes repeat claimed models, so this is bounded by the batch size.
     *
     * @param  list<string>  $exceptPages
     * @return array<string, array<string, list<string>>>
     */
    private static function changedItems(string $batch, array $exceptPages): array
    {
        $rows = self::query()->toBase()->useWritePdo()->where('batch', $batch)
            ->whereNotNull('page')->whereNotNull('model_key')->whereNotIn('page', $exceptPages)
            ->distinct()->get(['page', 'model', 'model_key']);
        $items = [];

        foreach ($rows as $row) {
            $items[(string) $row->page][(string) $row->model][] = (string) $row->model_key;
        }

        return $items;
    }
}
