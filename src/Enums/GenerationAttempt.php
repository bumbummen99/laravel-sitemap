<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Enums;

/** @internal What one attempt to build pending sitemap work left behind. */
enum GenerationAttempt
{
    /** Another process holds the generation lock and builds instead. */
    case LockHeld;

    /** The build published every pending change, or there was nothing to build. */
    case CaughtUp;

    /** Work is left: the build ran out of time, or more changes are pending after it published. */
    case Behind;

    /** Render jobs are rendering outdated entries in parallel; each queues the build when done. */
    case Rendering;

    /** Whether another process carries the pending work on: the lock holder or the render jobs. */
    public function continuesElsewhere(): bool
    {
        return $this === self::LockHeld || $this === self::Rendering;
    }
}
