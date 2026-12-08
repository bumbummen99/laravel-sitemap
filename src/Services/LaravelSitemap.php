<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;

class LaravelSitemap
{
    /** @return list<SitemapEntrySource> */
    public function entries(): array
    {
        $entries = config('laravel-sitemap.entries', []);

        if (! is_array($entries) || $entries === []) {
            throw new LogicException('Configure at least one sitemap entry.');
        }

        return array_values(array_map(function (string $entry): SitemapEntrySource {
            $instance = app($entry);

            if (! $instance instanceof SitemapEntrySource) {
                throw new LogicException("Invalid sitemap entry: {$entry}.");
            }

            if ($instance::MODIFICATION_PAGE === null
                && ($instance::TRACKED_MODELS !== [] || $instance::TRACKED_SETTINGS !== [])) {
                throw new LogicException("Missing sitemap modification page for {$entry}.");
            }

            return $instance;
        }, $entries));
    }

    /** @return list<string> */
    public function pagesForModel(Model $model, string $event): array
    {
        $pages = [];

        foreach ($this->entries() as $entry) {
            foreach ($entry::TRACKED_MODELS as $trackedModel) {
                if ($model instanceof $trackedModel && $entry->shouldTrackModelChange($model, $event)) {
                    if ($entry::MODIFICATION_PAGE === null) {
                        throw new LogicException('Missing sitemap modification page for '.$entry::class);
                    }

                    $pages[] = $entry::MODIFICATION_PAGE;

                    break;
                }
            }
        }

        return array_values(array_unique($pages));
    }

    /** @param class-string $settingsClass
     * @return list<string>
     */
    public function pagesForSettings(string $settingsClass): array
    {
        $pages = [];

        foreach ($this->entries() as $entry) {
            foreach ($entry::TRACKED_SETTINGS as $settings) {
                if (is_a($settingsClass, $settings, true)) {
                    if ($entry::MODIFICATION_PAGE === null) {
                        throw new LogicException('Missing sitemap modification page for '.$entry::class);
                    }

                    $pages[] = $entry::MODIFICATION_PAGE;

                    break;
                }
            }
        }

        return array_values(array_unique($pages));
    }

    public function mediaChanged(int|string $id): void
    {
        $pages = [];

        foreach ($this->entries() as $entry) {
            if ($entry::MODIFICATION_PAGE !== null && $entry->usesMedia($id)) {
                $pages[] = $entry::MODIFICATION_PAGE;
            }
        }

        if ($pages !== []) {
            SitemapChanges::record(array_values(array_unique($pages)));
        }
    }
}
