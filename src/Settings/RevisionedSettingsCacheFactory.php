<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Settings;

use Spatie\LaravelSettings\SettingsCache;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;

class RevisionedSettingsCacheFactory extends SettingsCacheFactory
{
    /** @param array<string, mixed> $config */
    protected function initializeCache(array $config): SettingsCache
    {
        return new RevisionedSettingsCache(
            $config['enabled'] ?? false,
            $config['store'] ?? null,
            $config['prefix'] ?? null,
            $config['ttl'] ?? null,
            $config['memo'] ?? false,
        );
    }
}
