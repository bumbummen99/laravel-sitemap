<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use SkyRaptor\LaravelSitemap\Support\DeploymentTimestamp;
use Spatie\Sitemap\Sitemap;

class SitemapRenderer
{
    public function __construct(private LaravelSitemap $laravelSitemap) {}

    public function render(): string
    {
        $sitemap = Sitemap::create();
        $deployment = DeploymentTimestamp::get();

        foreach ($this->laravelSitemap->entries() as $entry) {
            $sitemap->add($entry->toUrl($deployment));
        }

        return $sitemap->render();
    }
}
