<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;

class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 15;

    /** Seconds a recorded change waits before its build runs, so later changes share it. */
    public static function debounceSeconds(): int
    {
        $seconds = config('laravel-sitemap.debounce', 10);

        return is_int($seconds) && $seconds >= 0
            ? $seconds
            : throw new LogicException('The sitemap debounce must be a non-negative number of seconds.');
    }

    /** The uniqueness lock must outlive the debounce delay, or every save would queue a build. */
    public function uniqueFor(): int
    {
        return 300 + self::debounceSeconds();
    }

    public function handle(SitemapGenerator $generator): void
    {
        // A build consumes a bounded number of changes, so keep going until the backlog is gone.
        if ($generator->generate() !== null && SitemapChange::hasPending()) {
            self::dispatch();
        }
    }
}
