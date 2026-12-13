<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\ChangeStrategies;

use InvalidArgumentException;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapSettings;
use SkyRaptor\LaravelSitemap\Contracts\ChangeStrategy;
use SkyRaptor\LaravelSitemap\Contracts\TrackedSettings;

/** Re-renders the whole entry when the listed spatie/laravel-settings classes are saved. */
final readonly class SettingsChanges implements ChangeStrategy
{
    /** @var non-empty-list<class-string<TrackedSettings>> */
    private array $settings;

    /** @param list<mixed> $settings */
    public function __construct(array $settings)
    {
        if ($settings === []) {
            throw new InvalidArgumentException('A settings change strategy requires at least one settings class.');
        }

        $validated = [];

        foreach ($settings as $class) {
            if (! is_string($class) || ! is_a($class, TrackedSettings::class, true)
                || ! in_array(TracksSitemapSettings::class, class_uses_recursive($class), true)) {
                throw new InvalidArgumentException('Tracked settings must implement '.TrackedSettings::class.' and use '.TracksSitemapSettings::class.'.');
            }

            $validated[] = $class;
        }

        $this->settings = array_values(array_unique($validated));
    }

    public function key(): string
    {
        $settings = $this->settings;
        sort($settings);

        return 'settings:'.hash('sha256', implode(',', $settings));
    }

    /** @return non-empty-list<class-string<TrackedSettings>> */
    public function settings(): array
    {
        return $this->settings;
    }
}
