<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

/**
 * Change strategies an integration package adds to every SitemapEntry with a modification page.
 * Register implementations by tagging them with this interface name in the container.
 */
interface SharedChangeStrategies
{
    /**
     * Identifies the shared configuration, so cached dependency indexes rebuild when it changes.
     */
    public function fingerprint(): string;

    /**
     * @param  list<ChangeStrategy>  $own  The entry's own strategies, which take precedence.
     * @return list<ChangeStrategy>
     */
    public function strategies(array $own): array;
}
