<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use SkyRaptor\LaravelSitemap\Services\SitemapCacheStore;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use Throwable;

/**
 * @internal Renders one entry as a whole for the build in progress, so several workers render a
 * large sitemap in parallel. It renders in resumable chunks and continues in a new job when it
 * runs long; the build applies the URLs once every entry is rendered.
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

    /** A build that asks again while the entry waits for a worker queues nothing. */
    public function uniqueId(): string
    {
        return "{$this->build}:{$this->entryKey}";
    }

    public function handle(SitemapGenerator $generator, SitemapCacheStore $store): void
    {
        $deadline = microtime(true) + $this->timeout / 2;

        // Only one worker renders an entry at a time; the other one leaves it to it.
        $store->lock("sitemap:render:{$this->entryKey}")->get(function () use ($generator, $deadline): void {
            if ($generator->renderEntry($this->build, $this->entryKey, $deadline)) {
                GenerateSitemap::dispatch();
            } else {
                self::dispatch($this->build, $this->entryKey);
            }
        });
    }

    /** Out of retries: let the build carry the entry on, so it is not left waiting. */
    public function failed(?Throwable $exception): void
    {
        GenerateSitemap::dispatch();
    }
}
