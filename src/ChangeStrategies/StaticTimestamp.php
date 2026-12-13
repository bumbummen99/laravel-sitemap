<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\ChangeStrategies;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use SkyRaptor\LaravelSitemap\Contracts\DeploymentStrategy;

final readonly class StaticTimestamp implements DeploymentStrategy
{
    private CarbonImmutable $timestamp;

    public function __construct(CarbonInterface $timestamp)
    {
        $this->timestamp = CarbonImmutable::instance($timestamp);
    }

    public function key(): string
    {
        return 'static:'.$this->timestamp->format('Y-m-d\TH:i:s.uP');
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->key());
    }

    public function lastModifiedAt(string $entryClass): CarbonInterface
    {
        return $this->timestamp;
    }

    public function synchronize(string $entryClass): void {}
}
