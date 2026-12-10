<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Simulation;

use InvalidArgumentException;

/** The traffic SITEMAP_SIMULATION_USERS concurrent users (one million by default) cause in the simulations. */
final class SimulatedTraffic
{
    public const int TICK_SECONDS = 30;

    /** Per tick at peak: one in five hundred users changes content. */
    public const float WRITES_PER_USER = 0.002;

    /** Per tick at peak: one in fifty users causes a sitemap read. */
    public const float READS_PER_USER = 0.02;

    /** How much a viral spike multiplies the traffic, and how often one happens. */
    public const int SPIKE_FACTOR = 4;

    public const float SPIKE_CHANCE = 0.05;

    public static function users(): int
    {
        $users = (int) (getenv('SITEMAP_SIMULATION_USERS') ?: 1_000_000);

        if ($users < 1_000_000) {
            throw new InvalidArgumentException('SITEMAP_SIMULATION_USERS must be at least 1,000,000: fewer users never build up a change backlog worth compacting.');
        }

        return $users;
    }

    public static function writesPerSecond(int $users): float
    {
        return $users * self::WRITES_PER_USER / self::TICK_SECONDS;
    }

    public static function readsPerSecond(int $users): float
    {
        return $users * self::READS_PER_USER / self::TICK_SECONDS;
    }
}
