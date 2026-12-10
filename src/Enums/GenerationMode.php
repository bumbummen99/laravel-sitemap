<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Enums;

use LogicException;

/** Where stale sitemap entries are rebuilt. */
enum GenerationMode: string
{
    /** A queue worker rebuilds after each recorded change. */
    case Queue = 'queue';

    /** Changes are only recorded; the next sitemap request rebuilds before responding. */
    case Request = 'request';

    public static function fromConfiguration(): self
    {
        $mode = config('laravel-sitemap.generation', 'auto');

        if ($mode === 'auto') {
            return self::defaultQueueIsSync() ? self::Request : self::Queue;
        }

        return (is_string($mode) ? self::tryFrom($mode) : null)
            ?? throw new LogicException("The sitemap generation mode must be 'auto', 'queue', or 'request'.");
    }

    /** A sync queue would run each rebuild inside the request that saved the change. */
    private static function defaultQueueIsSync(): bool
    {
        $connection = config('queue.default');

        return is_string($connection) && config("queue.connections.{$connection}.driver") === 'sync';
    }
}
