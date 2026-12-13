<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapChanges;
use SkyRaptor\LaravelSitemap\Services\SitemapDependencies;

/** @internal Records the pages of entries tracking a model when it is created, updated or deleted. */
final class ModelChangeTracking
{
    public static function register(): void
    {
        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: *", static function (string $name, array $payload) use ($event): void {
                $model = $payload[0] ?? null;

                if ($model instanceof Model) {
                    self::record($model, $event);
                }
            });
        }
    }

    /** @param 'created'|'updated'|'deleted' $event */
    private static function record(Model $model, string $event): void
    {
        $changes = app(SitemapDependencies::class)->changesForModel($model, $event);

        // Preserve the transactional trait's behavior for operations it does not wrap.
        if ($changes === [] || (in_array(TracksSitemapChanges::class, class_uses_recursive($model), true)
            && $model->getConnection()->transactionLevel() === 0)) {
            return;
        }

        foreach ($changes as $change) {
            if ($change['model'] === null) {
                SitemapChanges::record([$change['page']], $model->getConnectionName());
            } else {
                SitemapChanges::recordKeys([$change['page']], $change['model'], $change['keys'], $model->getConnectionName());
            }
        }
    }
}
