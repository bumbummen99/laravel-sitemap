<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\ChangeStrategies;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\DeploymentStrategy;
use SkyRaptor\LaravelSitemap\Services\SitemapArtifactStates;

final readonly class FileModificationTime implements DeploymentStrategy
{
    /** @var non-empty-list<string> */
    private array $paths;

    /** @param list<mixed> $paths */
    public function __construct(array $paths)
    {
        if ($paths === []) {
            throw new LogicException('A file modification strategy requires at least one path.');
        }

        foreach ($paths as $path) {
            if (! is_string($path) || $path === '') {
                throw new LogicException('File modification strategy paths must be non-empty strings.');
            }
        }

        $this->paths = $paths;
    }

    public function key(): string
    {
        $artifacts = array_map(SitemapArtifactStates::artifact(...), $this->paths);
        sort($artifacts);

        return 'file-mtime:'.hash('sha256', implode(',', $artifacts));
    }

    public function fingerprint(): string
    {
        $files = [];

        foreach ($this->paths as $path) {
            $files[SitemapArtifactStates::artifact($path)] = $this->modifiedAt($path)->format('Y-m-d\TH:i:s.uP');
        }

        ksort($files);

        return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
    }

    public function lastModifiedAt(string $entryClass): CarbonInterface
    {
        $latest = null;

        foreach ($this->paths as $path) {
            $modifiedAt = $this->modifiedAt($path);
            $latest = $latest === null ? $modifiedAt : $latest->max($modifiedAt);
        }

        return $latest;
    }

    public function synchronize(string $entryClass): void {}

    private function modifiedAt(string $path): CarbonImmutable
    {
        clearstatcache(true, $path);

        if (! is_file($path) || ! is_readable($path)) {
            throw new LogicException("Sitemap file dependency [{$path}] must be a readable file.");
        }

        $modifiedAt = filemtime($path);

        if ($modifiedAt === false) {
            throw new LogicException("Unable to read the modification time for sitemap dependency [{$path}].");
        }

        return CarbonImmutable::createFromTimestamp($modifiedAt);
    }
}
