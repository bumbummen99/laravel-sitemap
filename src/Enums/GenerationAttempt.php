<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Enums;

/** @internal What one attempt to build pending sitemap work left behind. */
enum GenerationAttempt
{
    /** Another process holds the generation lock and builds instead. */
    case LockHeld;

    /** The build took every pending change, or there was nothing to take. */
    case CaughtUp;

    /** The build took as many changes as one build may, so more are probably waiting. */
    case Behind;

    /** Render jobs are rendering outdated entries in parallel; the last one queues the build. */
    case Rendering;

    /** Whether another process carries the pending work on: the lock holder or the render jobs. */
    public function continuesElsewhere(): bool
    {
        return $this === self::LockHeld || $this === self::Rendering;
    }
}
