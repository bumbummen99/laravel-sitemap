<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

/**
 * What an entry's URLs depend on. Implement DeploymentStrategy or EventDrivenStrategy, or use the
 * built-in SettingsChanges and MediaChanges strategies.
 */
interface ChangeStrategy
{
    /** A stable identifier, unique per strategy class within the entry, of 1 to 191 bytes. */
    public function key(): string;
}
