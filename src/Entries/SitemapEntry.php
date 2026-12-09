<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Entries;

use Spatie\Sitemap\Tags\Url;

abstract class SitemapEntry extends SitemapEntrySource
{
    abstract public function getUrl(): string;

    public function toUrl(): Url
    {
        return $this->createUrl($this->getUrl(), $this->getLastModificationDate());
    }

    /** @return iterable<Url> */
    public function urls(): iterable
    {
        yield $this->toUrl();
    }
}
