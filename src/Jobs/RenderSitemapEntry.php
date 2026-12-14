<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use SkyRaptor\LaravelSitemap\Enums\RenderOutcome;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Support\Deadline;
use Throwable;

/**
 * @internal Renders chunks of one outdated entry for the build in progress. Each job enlists one
 * more while chunks are left, so all free workers render a large entry in parallel without
 * flooding the queue. The job staging the entry's last chunk queues the build again.
 */
class RenderSitemapEntry implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $build,
        public readonly string $entryKey,
    ) {}

    /** At most one job per entry waits for a worker; asking again meanwhile queues nothing. */
    public function uniqueId(): string
    {
        return "{$this->build}:{$this->entryKey}";
    }

    public function handle(SitemapGenerator $generator): void
    {
        $deadline = Deadline::in($this->timeout / 2);
        // A job run inline renders the rest itself, rather than nesting further jobs.
        $enlisted = $this->job === null || $this->job instanceof SyncJob;

        $outcome = $generator->renderEntry(
            $this->build,
            $this->entryKey,
            $deadline,
            // An attempt that died may still lease a chunk, so a retry takes chunks over.
            takeOver: $this->attempts() > 1,
            moreWork: function () use (&$enlisted): void {
                if (! $enlisted) {
                    $enlisted = true;
                    self::dispatch($this->build, $this->entryKey);
                }
            },
        );

        match ($outcome) {
            RenderOutcome::Rendered => GenerateSitemap::dispatch(),
            RenderOutcome::Paused => self::dispatch($this->build, $this->entryKey),
            // The workers staging the last chunks queue the build.
            RenderOutcome::RenderingElsewhere => null,
        };
    }

    /** Out of retries: let the build carry the entry on, so it is not left waiting. */
    public function failed(?Throwable $exception): void
    {
        GenerateSitemap::dispatch();
    }
}
