<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use SkyRaptor\LaravelSitemap\Services\SitemapDependencies;
use SkyRaptor\LaravelSitemap\Services\SitemapMediaUsages;

class IndexSitemapMediaCommand extends Command
{
    private const int CHUNK_SIZE = 500;

    protected $signature = 'sitemap:index-media
        {model?* : Models implementing UsesSitemapMedia; defaults to the models tracked by the configured entries}';

    protected $description = 'Index which media existing records show, e.g. after adopting UsesSitemapMedia.';

    public function handle(SitemapDependencies $dependencies, SitemapMediaUsages $usages): int
    {
        $models = $this->argument('model');
        $models = is_array($models) && $models !== [] ? $models : $dependencies->modelsUsingMedia();

        foreach ($models as $model) {
            if (! is_string($model) || ! is_subclass_of($model, Model::class) || ! is_subclass_of($model, UsesSitemapMedia::class)) {
                $this->components->error('Not an Eloquent model implementing '.UsesSitemapMedia::class.': '.(is_string($model) ? $model : gettype($model)));

                return self::FAILURE;
            }

            $count = 0;

            $model::query()->chunkById(self::CHUNK_SIZE, function (Collection $records) use ($usages, &$count): void {
                $usages->sync($records);
                $count += $records->count();
            });

            $this->components->info("Indexed the media of {$count} {$model} records.");
        }

        return self::SUCCESS;
    }
}
