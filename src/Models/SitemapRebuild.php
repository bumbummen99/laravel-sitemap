<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;

class SitemapRebuild extends Model
{
    private const int STATE_ID = 1;

    public $timestamps = false;

    /** Advance the request versions inside the same transaction as the page changes. */
    public static function recordRequest(string $connection, bool $full): void
    {
        $query = self::on($connection);
        $query->upsert(
            [['id' => self::STATE_ID, 'requested_version' => 0, 'completed_version' => 0, 'full_version' => 0]],
            ['id'],
            ['id'],
        );

        $state = $query->whereKey(self::STATE_ID);
        $state->increment('requested_version');

        if ($full) {
            $state->increment('full_version');
        }
    }

    /** @return array{requested: int, full: int} */
    public static function currentVersions(): array
    {
        $state = self::query()->useWritePdo()->find(self::STATE_ID);

        return [
            'requested' => (int) ($state?->getAttribute('requested_version') ?? 0),
            'full' => (int) ($state?->getAttribute('full_version') ?? 0),
        ];
    }

    public static function hasPendingRequest(): bool
    {
        return self::query()->useWritePdo()->whereColumn('requested_version', '>', 'completed_version')->exists();
    }

    public static function completeIfCurrent(int $requestedVersion): void
    {
        self::query()->whereKey(self::STATE_ID)->where('requested_version', $requestedVersion)
            ->update(['completed_version' => $requestedVersion]);
    }
}
