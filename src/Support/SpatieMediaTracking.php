<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use LogicException;

/** @internal */
class SpatieMediaTracking
{
    public function register(): void
    {
        $owner = config('laravel-sitemap.media_owner');
        $mediaClass = 'Spatie\MediaLibrary\MediaCollections\Models\Media';
        $media = config('media-library.media_model', $mediaClass);

        if (! is_string($owner) || ! is_subclass_of($owner, Model::class)
            || ! is_string($media) || ! is_a($media, $mediaClass, true)) {
            throw new LogicException('Sitemap media tracking requires Spatie Media Library and an Eloquent media owner.');
        }

        $changed = static function (Model $file) use ($owner): void {
            $id = $file->getAttribute('model_id');

            if ($file->getAttribute('model_type') === (new $owner)->getMorphClass() && (is_int($id) || is_string($id))) {
                app(DeferredMediaChanges::class)->add($id, $file->getConnection());
            }
        };

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: {$media}", $changed);
        }

        foreach ([
            'Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent',
            'Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent',
            'Spatie\MediaLibrary\ResponsiveImages\Events\ResponsiveImagesGeneratedEvent',
        ] as $event) {
            Event::listen($event, static function (object $event) use ($changed): void {
                if (($event->media ?? null) instanceof Model) {
                    $changed($event->media);
                }
            });
        }

        foreach (['updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: {$owner}", static function (Model $item): void {
                $id = $item->getKey();

                if (is_int($id) || is_string($id)) {
                    app(DeferredMediaChanges::class)->add($id, $item->getConnection());
                }
            });
        }
    }
}
