<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Composer\InstalledVersions;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use LogicException;
use ReflectionClass;
use SkyRaptor\LaravelSitemap\Contracts\ChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\DeploymentStrategy;
use SkyRaptor\LaravelSitemap\Contracts\FingerprintedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;

/**
 * @internal Identifies the code an entry renders its URLs with, without reading its models: the
 * source of the entry and its tracked models with their parents and traits, the registered routes,
 * the installed package versions and the entry's own fingerprint values. A deployment re-renders an
 * entry listing models only when this changed.
 */
class SitemapEntryFingerprint
{
    /** @var array<string, string> */
    private array $sourceHashes = [];

    private ?string $environment = null;

    public function __construct(
        private readonly Router $router,
        private readonly SitemapEntries $entries,
    ) {}

    public function of(SitemapEntry $entry, bool $synchronizeStrategies = false): string
    {
        $classes = [$entry::class, ...$this->entries->models($entry)];
        $entryClass = $entry::class;
        $strategies = $this->entries->strategies($entry);
        $deploymentStrategies = array_values(array_filter($strategies, static fn (ChangeStrategy $strategy): bool => $strategy instanceof DeploymentStrategy));
        $recordedStrategies = array_values(array_filter($strategies, static fn (ChangeStrategy $strategy): bool => ! $strategy instanceof DeploymentStrategy));

        if ($synchronizeStrategies) {
            foreach ($deploymentStrategies as $strategy) {
                $strategy->synchronize($entry::class);
            }
        }

        $values = [
            'sources' => array_map($this->sourceHash(...), $classes),
            'environment' => $this->environment(),
            'entry' => $entry instanceof FingerprintedSitemapEntry ? $entry->sitemapFingerprint() : null,
        ];

        if ($deploymentStrategies !== []) {
            $values['deployment_strategies'] = [];

            foreach ($deploymentStrategies as $strategy) {
                $fingerprint = $strategy->fingerprint();

                if (preg_match('/\A[a-f0-9]{64}\z/', $fingerprint) !== 1) {
                    throw new LogicException('Deployment strategy fingerprints must be lowercase SHA-256 values.');
                }

                $values['deployment_strategies'][] = [
                    $strategy::class,
                    $strategy->key(),
                    $fingerprint,
                    $strategy->lastModifiedAt($entryClass)?->format('Y-m-d\TH:i:s.uP'),
                ];
            }
        }

        if ($recordedStrategies !== []) {
            $values['recorded_strategies'] = array_map(
                static fn (ChangeStrategy $strategy): array => [$strategy::class, $strategy->key()],
                $recordedStrategies,
            );
        }

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /** @param  class-string  $class */
    private function sourceHash(string $class): string
    {
        if (isset($this->sourceHashes[$class])) {
            return $this->sourceHashes[$class];
        }

        $files = [];
        $pending = [new ReflectionClass($class)];

        while (($reflection = array_pop($pending)) !== null) {
            $file = $reflection->getFileName();

            if ($file !== false && ! isset($files[$file])) {
                // Contents only: paths differ between releases of the same code.
                if (! is_file($file) || ! is_readable($file)) {
                    throw new LogicException("Sitemap entry source [{$file}] must be a readable file.");
                }

                $hash = hash_file('sha256', $file);

                if ($hash === false) {
                    throw new LogicException("Unable to hash sitemap entry source [{$file}].");
                }

                $files[$file] = $hash;
            }

            array_push($pending, ...array_values($reflection->getTraits()));

            if (($parent = $reflection->getParentClass()) !== false) {
                $pending[] = $parent;
            }
        }

        $hashes = array_values($files);
        sort($hashes);

        return $this->sourceHashes[$class] = hash('sha256', implode(',', $hashes));
    }

    /** What every entry's URLs may depend on: routes, the application URL and installed packages. */
    private function environment(): string
    {
        if ($this->environment !== null) {
            return $this->environment;
        }

        $routes = array_map(
            static fn (Route $route): string => implode(' ', [implode('|', $route->methods()), (string) $route->getDomain(), $route->uri(), (string) $route->getName()]),
            $this->router->getRoutes()->getRoutes(),
        );
        sort($routes);

        $packages = [];

        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $packages[$package] = (InstalledVersions::getReference($package) ?? '').'@'.(InstalledVersions::getVersion($package) ?? '');
        }

        ksort($packages);

        return $this->environment = hash('sha256', json_encode([$routes, config('app.url'), $packages], JSON_THROW_ON_ERROR));
    }
}
