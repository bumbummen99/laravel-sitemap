<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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
     * The batch the next build consumes: the one a failed build claimed, so its retry reuses the
     * staged results, or else the oldest committed changes, at most one build's worth. Hold the
     * generation lock.
     */
    public static function capture(): SitemapChangeBatch
    {
        return self::claimedBatch() ?? self::claim();
    }

    private static function claimedBatch(): ?SitemapChangeBatch
    {
        $claimed = self::query()->toBase()->useWritePdo()->whereNotNull('batch')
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

        return SitemapChangeBatch::claimed($batch, $firstId, $lastId, $changes, $isFull, $pages);
    }
}
