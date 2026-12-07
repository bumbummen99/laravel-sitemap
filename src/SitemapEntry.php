<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use Spatie\Sitemap\Tags\Url;

abstract class SitemapEntry
{
    public const ?string MODIFICATION_PAGE = null;

    public const bool UPDATED_ON_DEPLOYMENT = false;

    /** @var list<class-string<Model>> */
    public const array TRACKED_MODELS = [];

    /** @var list<class-string> */
    public const array TRACKED_SETTINGS = [];

    public ?float $priority = null;

    public ?string $changeFrequency = Url::CHANGE_FREQUENCY_MONTHLY;

    abstract public function getUrl(): string;

    public function usesMedia(int|string $id): bool
    {
        return false;
    }

    public function shouldTrackModelChange(Model $model, string $event): bool
    {
        return true;
    }

    public function getLastModificationDate(CarbonInterface $lastDeployment): CarbonInterface
    {
        if (static::MODIFICATION_PAGE === null) {
            return $lastDeployment;
        }

        $modified = PageModification::query()->useWritePdo()->whereKey(static::MODIFICATION_PAGE)->first()?->last_modified_at;

        if ($modified !== null) {
            return static::UPDATED_ON_DEPLOYMENT ? $modified->max($lastDeployment) : $modified;
        }

        $latest = $lastDeployment;
        $customQueries = [];

        foreach ($this->trackedModelQueries() as $query) {
            $model = $query->getModel()::class;

            if (! in_array($model, static::TRACKED_MODELS, true) || isset($customQueries[$model])) {
                throw new LogicException("Invalid or duplicate sitemap query for {$model}.");
            }

            $customQueries[$model] = $query;
        }

        foreach (static::TRACKED_MODELS as $model) {
            $updated = ($customQueries[$model] ?? $model::query())->useWritePdo()->latest('updated_at')->value('updated_at');

            if ($updated !== null) {
                $latest = $latest->max($updated);
            }
        }

        return $latest;
    }

    /** @return list<Builder<covariant Model>> */
    protected function trackedModelQueries(): array
    {
        return [];
    }

    public function toUrl(CarbonInterface $lastDeployment): Url
    {
        $url = Url::create($this->getUrl())->setLastModificationDate($this->getLastModificationDate($lastDeployment));

        if ($this->changeFrequency !== null) {
            $url->setChangeFrequency($this->changeFrequency);
        }

        if ($this->priority !== null) {
            $url->setPriority($this->priority);
        }

        return $url;
    }
}
