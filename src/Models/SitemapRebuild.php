<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * Rebuild requests as counters: a build is pending while requested_version is ahead of
 * completed_version, and advancing full_version makes the next build render every entry.
 *
 * @property int $requested_version
 * @property int $completed_version
 * @property int $full_version
 * @property int|null $snapshot_revision
 */
class SitemapRebuild extends Model
{
    private const int ID = 1;

    public $timestamps = false;

    protected $attributes = ['requested_version' => 0, 'completed_version' => 0, 'full_version' => 0];

    protected $casts = [
        'requested_version' => 'integer',
        'completed_version' => 'integer',
        'full_version' => 'integer',
        'snapshot_revision' => 'integer',
    ];

    /** Advance the request versions inside the same transaction as the page changes. */
    public static function recordRequest(string $connection, bool $full): void
    {
        $query = self::on($connection);
        $query->upsert(
            [['id' => self::ID, 'requested_version' => 0, 'completed_version' => 0, 'full_version' => 0]],
            ['id'],
            ['id'],
        );

        $state = $query->whereKey(self::ID);
        $state->increment('requested_version');

        if ($full) {
            $state->increment('full_version');
        }
    }

    /** The current request state, or an empty state before the first request. */
    public static function current(): self
    {
        return self::query()->useWritePdo()->find(self::ID) ?? new self;
    }

    /** Ensure and lock the state row while a snapshot is committed or published. */
    public static function lockCurrent(Connection $connection): self
    {
        $query = self::on($connection->getNameWithReadWriteType());
        $query->upsert(
            [['id' => self::ID, 'requested_version' => 0, 'completed_version' => 0, 'full_version' => 0]],
            ['id'],
            ['id'],
        );

        return $query->useWritePdo()->lockForUpdate()->findOrFail(self::ID);
    }

    public static function hasPendingRequest(): bool
    {
        return self::query()->useWritePdo()->whereColumn('requested_version', '>', 'completed_version')->exists();
    }

    /** @return array{pending: bool, revision: int|null} */
    public static function requestState(): array
    {
        $state = self::query()->useWritePdo()
            ->select(['requested_version', 'completed_version'])
            ->addSelect(['snapshot_revision' => SitemapSnapshot::query()->select('revision')->whereKey(SitemapSnapshot::ID)])
            ->find(self::ID);

        return [
            'pending' => $state !== null && $state->requested_version > $state->completed_version,
            'revision' => $state?->snapshot_revision,
        ];
    }

    /** Mark this request complete unless a newer request arrived in the meantime. */
    public function complete(): void
    {
        self::query()->whereKey(self::ID)->where('requested_version', $this->requested_version)
            ->update(['completed_version' => $this->requested_version]);
    }
}
