<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

/**
 * A point in time after which no further work starts. Measured on the monotonic clock, so wall
 * clock adjustments such as NTP corrections neither extend nor cut a job's time budget.
 */
final readonly class Deadline
{
    private function __construct(private int|float $at) {}

    public static function in(float $seconds): self
    {
        return new self(self::now() + $seconds * 1_000_000_000);
    }

    public function passed(): bool
    {
        return self::now() >= $this->at;
    }

    private static function now(): int|float
    {
        return hrtime(true);
    }
}
