<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use SkyRaptor\LaravelSitemap\Services\SitemapMediaUsages;

/** @internal Keeps the media usage index of UsesSitemapMedia records in sync with their model events. */
final class MediaUsageTracking
{
    public static function register(): void
    {
        // One instance remembers each record's usages from updating until updated.
        $usages = app(SitemapMediaUsages::class);

        Event::listen('eloquent.updating: *', static function (string $name, array $payload) use ($usages): void {
            $model = $payload[0] ?? null;

            if ($model instanceof Model && $model instanceof UsesSitemapMedia) {
                $usages->rememberBeforeUpdate($model);
            }
        });

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: *", static function (string $name, array $payload) use ($event, $usages): void {
                $model = $payload[0] ?? null;

                if (! $model instanceof Model || ! $model instanceof UsesSitemapMedia) {
                    return;
                }

                match ($event) {
                    'created' => $usages->sync([$model]),
                    'updated' => $usages->syncIfChanged($model),
                    'deleted' => $usages->forget($model),
                };
            });
        }
    }
}
