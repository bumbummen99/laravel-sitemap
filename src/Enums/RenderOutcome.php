<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Enums;

/** @internal Where one worker left the rendering of an outdated entry. */
enum RenderOutcome
{
    /** Every chunk of the entry is staged, or the build is no longer in progress. */
    case Rendered;

    /** Every chunk left is leased by other workers, which stage them. */
    case RenderingElsewhere;

    /** The deadline passed while chunks were left to reserve. */
    case Paused;
}
