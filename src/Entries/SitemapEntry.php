<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Carbon\CarbonInterface;
use Spatie\Sitemap\Tags\Url;

abstract class SitemapEntry extends SitemapEntrySource
{
    abstract public function getUrl(): string;

    public function toUrl(CarbonInterface $lastDeployment): Url
    {
        return $this->createUrl($this->getUrl(), $this->getLastModificationDate($lastDeployment));
    }

    /** @return iterable<Url> */
    public function urls(CarbonInterface $lastDeployment): iterable
    {
        yield $this->toUrl($lastDeployment);
    }
}
