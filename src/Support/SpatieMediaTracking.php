<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use LogicException;

/** @internal Records media changes of the configured owners through Spatie Media Library events. */
class SpatieMediaTracking
{
    private const string MEDIA_MODEL = 'Spatie\MediaLibrary\MediaCollections\Models\Media';

    /** @var array<string, class-string<Model>>|null Owner classes keyed by their morph class. */
    private ?array $owners = null;

    public function register(): void
    {
        $media = config('media-library.media_model', self::MEDIA_MODEL);

        if (! is_string($media) || ! is_a($media, self::MEDIA_MODEL, true) || $this->owners() === []) {
            throw new LogicException('Sitemap media tracking requires Spatie Media Library and an Eloquent media owner.');
        }

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: {$media}", $this->record(...));
        }

        foreach ([
            'Spatie\MediaLibrary\Conversions\Events\ConversionHasBeenCompletedEvent',
            'Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent',
            'Spatie\MediaLibrary\ResponsiveImages\Events\ResponsiveImagesGeneratedEvent',
        ] as $event) {
            Event::listen($event, function (object $event): void {
                if (($event->media ?? null) instanceof Model) {
                    $this->record($event->media);
                }
            });
        }

        foreach ($this->owners() as $owner) {
            $this->listenToOwnerChanges($owner);
        }
    }

    /** Records a change of a Spatie media model, e.g. after it was saved without events. */
    public function record(Model $media): void
    {
        $owners = $this->owners();

        // The original owner also changed when media is moved to another model.
        foreach ([
            [$media->getAttribute('model_type'), $media->getAttribute('model_id')],
            [$media->getOriginal('model_type'), $media->getOriginal('model_id')],
        ] as [$type, $key]) {
            if (is_string($type) && isset($owners[$type]) && (is_int($key) || is_string($key))) {
                app(DeferredMediaChanges::class)->add($owners[$type], $key, $media->getConnection());
            }
        }
    }

    /** @param  class-string<Model>  $owner */
    private function listenToOwnerChanges(string $owner): void
    {
        foreach (['updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: {$owner}", static function (Model $item) use ($owner): void {
                $key = $item->getKey();

                if (is_int($key) || is_string($key)) {
                    app(DeferredMediaChanges::class)->addOwner($owner, $key, $item->getConnection());
                }
            });
        }
    }

    /** @return array<string, class-string<Model>> */
    private function owners(): array
    {
        if ($this->owners === null) {
            $this->owners = [];

            foreach (MediaOwners::fromConfiguration()->owners as $owner) {
                $this->owners[(new $owner)->getMorphClass()] = $owner;
            }
        }

        return $this->owners;
    }
}
