<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

/**
 * The entry depends on instances of the listed classes, e.g. settings managed by an integration
 * package. The integration reports their changes with SitemapChanges::recordDependencyChange().
 */
interface DependencyChangeStrategy extends ChangeStrategy
{
    /** @return non-empty-list<class-string> */
    public function dependencies(): array;
}
