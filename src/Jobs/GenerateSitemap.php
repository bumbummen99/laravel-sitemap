<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;
use SkyRaptor\LaravelSitemap\Enums\GenerationAttempt;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use SkyRaptor\LaravelSitemap\Support\Deadline;
use Throwable;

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

    /**
     * How long a queued build holds off duplicates. It must outlive the debounce delay, or every
     * save would queue a build. A reader's build request uses it too: builds settle that request
     * sooner, and expiry only covers a lost worker by letting one more reader queue a build.
     */
    public static function holdSeconds(): int
    {
        return 300 + self::debounceSeconds();
    }

    public function uniqueFor(): int
    {
        return self::holdSeconds();
    }

    public function handle(SitemapGenerator $generator, SitemapSnapshotCache $cache): void
    {
        // A backlog drains in bounded batches back to back; half the timeout leaves room for the last one.
        $deadline = Deadline::in($this->timeout / 2);

        do {
            // An attempt that died may still lease a chunk, so a retry takes chunks over.
            $attempt = $generator->tryGeneratePending($deadline, takeOver: $this->attempts() > 1);
        } while ($attempt === GenerationAttempt::Behind && ! $deadline->passed());

        if ($attempt->continuesElsewhere()) {
            return;
        }

        if ($attempt === GenerationAttempt::Behind || SitemapChange::hasPending()) {
            self::dispatch();

            return;
        }

        $cache->settleBuildRequest();
    }

    /** Out of retries: let the next reader queue a fresh build instead of waiting for expiry. */
    public function failed(?Throwable $exception): void
    {
        app(SitemapSnapshotCache::class)->settleBuildRequest();
    }
}
