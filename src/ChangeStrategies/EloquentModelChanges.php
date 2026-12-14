<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\ChangeStrategies;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use SkyRaptor\LaravelSitemap\Contracts\EventDrivenStrategy;

/**
 * Re-renders the URLs of changed models, or the whole entry, when the listed models are created,
 * updated or deleted. Integrations can also report changes to the models' related data as updates.
 */
final readonly class EloquentModelChanges implements EventDrivenStrategy
{
    private const array EVENTS = ['created', 'updated', 'deleted'];

    /** @var list<class-string<Model>> */
    private array $models;

    /** @var list<'created'|'updated'|'deleted'> */
    private array $events;

    /**
     * @param  list<mixed>  $models
     * @param  list<mixed>  $events
     * @param  (Closure(Model, 'created'|'updated'|'deleted'): bool)|null  $when  Ignores model events it rejects; bulk changes recorded with modelsChanged() always apply.
     * @param  bool  $relatedUpdates  Whether changes to related data the models own or show count as updates.
     */
    public function __construct(
        array $models,
        array $events = self::EVENTS,
        private bool $wholeEntry = false,
        private ?Closure $when = null,
        private bool $relatedUpdates = true,
    ) {
        if ($models === [] || $events === []) {
            throw new InvalidArgumentException('Eloquent change strategies require models and events.');
        }

        $validatedModels = [];

        foreach ($models as $model) {
            if (! is_string($model) || ! is_a($model, Model::class, true)) {
                throw new InvalidArgumentException('Eloquent change strategy models must be Eloquent model class names.');
            }

            $validatedModels[] = $model;
        }

        $validatedEvents = [];

        foreach ($events as $event) {
            if (! is_string($event) || ! in_array($event, self::EVENTS, true)) {
                throw new InvalidArgumentException('Eloquent change strategy events must be created, updated, or deleted.');
            }

            $validatedEvents[] = $event;
        }

        $this->models = array_values(array_unique($validatedModels));
        $this->events = array_values(array_unique($validatedEvents));
    }

    /** The filter is code of the entry, so its source fingerprint already covers it. */
    public function key(): string
    {
        $models = $this->models;
        $events = $this->events;
        sort($models);
        sort($events);

        // Only an opt-out joins the key, so the keys and fingerprints of existing strategies stay the same.
        $options = $this->relatedUpdates ? [$models, $events, $this->wholeEntry] : [$models, $events, $this->wholeEntry, false];

        return 'eloquent:'.hash('sha256', json_encode($options, JSON_THROW_ON_ERROR));
    }

    public function followsRelatedUpdates(): bool
    {
        return $this->relatedUpdates;
    }

    /** @return list<class-string<Model>> */
    public function models(): array
    {
        return $this->models;
    }

    /** @return list<'created'|'updated'|'deleted'> */
    public function events(): array
    {
        return $this->events;
    }

    public function affectsWholeEntry(): bool
    {
        return $this->wholeEntry;
    }

    /**
     * @param  'created'|'updated'|'deleted'  $event
     * @return list<int|string>|null
     */
    public function affectedKeys(Model $model, string $event): ?array
    {
        if ($this->when !== null && ! ($this->when)($model, $event)) {
            return [];
        }

        if ($this->wholeEntry) {
            return null;
        }

        $keys = [];

        // A changed primary key outdates the URLs rendered for the old key too.
        foreach ([$model->getKey(), $model->getOriginal($model->getKeyName())] as $key) {
            if (is_int($key) || (is_string($key) && $key !== '')) {
                $keys[] = $key;
            }
        }

        $keys = array_values(array_unique($keys));

        return $keys === [] ? null : $keys;
    }
}
