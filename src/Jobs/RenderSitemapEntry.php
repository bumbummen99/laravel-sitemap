<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;

/**
 * @internal Renders one entry as a whole for a pending build, so several workers render a large
 * sitemap in parallel. The build lays out and publishes the URLs once every entry is staged.
 */
class RenderSitemapEntry implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $entryKey,
        public readonly ?int $revision,
        public readonly string $capture,
    ) {}

    /** A build that asks again while the entry renders queues nothing. */
    public function uniqueId(): string
    {
        return "{$this->capture}:{$this->entryKey}";
    }

    public function handle(SitemapGenerator $generator): void
    {
        $generator->stageEntry($this->entryKey, $this->revision, $this->capture);

        GenerateSitemap::dispatch();
    }
}
