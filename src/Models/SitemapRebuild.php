<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/** The row builds lock while they commit, so only one publishes at a time. Changes never touch it. */
class SitemapRebuild extends Model
{
    private const int ID = 1;

    public $timestamps = false;

    /** Ensure and lock the row while a snapshot is committed or published. */
    public static function lockCurrent(Connection $connection): void
    {
        $query = self::on($connection->getNameWithReadWriteType());
        $query->upsert([['id' => self::ID]], ['id'], ['id']);
        $query->useWritePdo()->lockForUpdate()->findOrFail(self::ID);
    }
}
