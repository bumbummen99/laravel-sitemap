<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\ChangeStrategies;

use Carbon\CarbonInterface;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\DeploymentStrategy;
use SkyRaptor\LaravelSitemap\Services\SitemapArtifactStates;

final readonly class FileContentHash implements DeploymentStrategy
{
    /** @var non-empty-list<string> */
    private array $paths;

    /** @param list<mixed> $paths */
    public function __construct(array $paths, private ?string $name = null)
    {
        if ($paths === []) {
            throw new LogicException('A file content hash strategy requires at least one path.');
        }

        foreach ($paths as $path) {
            if (! is_string($path) || $path === '') {
                throw new LogicException('File content hash strategy paths must be non-empty strings.');
            }
        }

        if ($name !== null && trim($name) === '') {
            throw new LogicException('A file content hash strategy name cannot be empty.');
        }

        $this->paths = $paths;
    }

    public function key(): string
    {
        $artifacts = array_map(SitemapArtifactStates::artifact(...), $this->paths);
        sort($artifacts);

        return 'file-hash:'.($this->name ?? hash('sha256', implode(',', $artifacts)));
    }

    public function fingerprint(): string
    {
        $states = app(SitemapArtifactStates::class);
        $files = [];

        foreach ($this->paths as $path) {
            $files[SitemapArtifactStates::artifact($path)] = $states->hash($path);
        }

        ksort($files);

        return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
    }

    /** The latest date any of the files was first seen with its current content. */
    public function lastModifiedAt(string $entryClass): ?CarbonInterface
    {
        $states = app(SitemapArtifactStates::class);
        $latest = null;

        foreach ($this->paths as $path) {
            $date = $states->lastModifiedAt($path);

            if ($date !== null && ($latest === null || $date->greaterThan($latest))) {
                $latest = $date;
            }
        }

        return $latest;
    }

    public function synchronize(string $entryClass): void
    {
        $states = app(SitemapArtifactStates::class);

        foreach ($this->paths as $path) {
            $states->observe($path);
        }
    }
}
