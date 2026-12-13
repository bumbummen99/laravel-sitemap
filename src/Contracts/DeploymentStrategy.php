<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

use Carbon\CarbonInterface;

/**
 * A dependency checked during deployment sync. Its date must remain stable throughout a build;
 * a changed fingerprint re-renders the whole entry.
 */
interface DeploymentStrategy extends ChangeStrategy
{
    /** Returns the current dependency's lowercase SHA-256 fingerprint without changing persisted state. */
    public function fingerprint(): string;

    /** The URL lastmod contributed by this dependency, when known. */
    public function lastModifiedAt(string $entryClass): ?CarbonInterface;

    /** Record a newly observed dependency state, e.g. a content hash and its detection time. */
    public function synchronize(string $entryClass): void;
}
