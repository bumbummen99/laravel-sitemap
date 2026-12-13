<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Concerns;

use Illuminate\Support\Facades\DB;
use LogicException;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapDependencies;
use SkyRaptor\LaravelSitemap\Support\TrackedSettingsRevision;
use Spatie\LaravelSettings\SettingsRepositories\DatabaseSettingsRepository;

trait TracksSitemapSettings
{
    private ?string $sitemapCacheRevision = null;

    public function __get(mixed $name): mixed
    {
        $this->sitemapCacheRevision ??= $this->revisionBeforeLoad();

        return parent::__get($name);
    }

    public function refresh(): self
    {
        $this->sitemapCacheRevision = $this->revisionBeforeLoad();

        parent::refresh();

        return $this;
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        $values = parent::__serialize();
        $values['_sitemapCacheRevision'] = DB::transactionLevel() === 0 ? $this->sitemapCacheRevision : null;

        return $values;
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $revision = $data['_sitemapCacheRevision'] ?? null;
        unset($data['_sitemapCacheRevision']);
        parent::__unserialize($data);
        $this->sitemapCacheRevision = is_string($revision) ? $revision : null;
    }

    public function sitemapCacheRevision(): ?string
    {
        return $this->sitemapCacheRevision;
    }

    public function save(): self
    {
        $repository = $this->settingsConfig()->getRepository();
        $connection = DB::connection();

        if (! $repository instanceof DatabaseSettingsRepository
            || $repository->getBuilder()->getQuery()->getConnection() !== $connection) {
            throw new LogicException('Tracked settings must use the default database connection.');
        }

        $this->sitemapCacheRevision = null;

        return $connection->transaction(function () use ($connection): self {
            parent::save();

            if (config('laravel-sitemap.settings_integration')) {
                $pages = app(SitemapDependencies::class)->pagesForSettings(static::class);
                SitemapChanges::record($pages, $connection->getName());
            }

            return $this;
        });
    }

    private function revisionBeforeLoad(): ?string
    {
        $repositories = config('settings.repositories', []);
        $cache = $repositories[static::repository()]['cache'] ?? config('settings.cache');

        if (! ($cache['enabled'] ?? false) || DB::transactionLevel() > 0) {
            return null;
        }

        // Capture the revision before reading settings so a delayed load cannot label old values as current.
        return TrackedSettingsRevision::for(static::class);
    }
}
