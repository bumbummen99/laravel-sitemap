<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Closure;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class CallbackSitemapEntry extends SitemapEntry
{
    /** @param Closure(): string $url */
    public function __construct(private Closure $url) {}

    public function modificationPage(): ?string
    {
        return 'callback';
    }

    public function getUrl(): string
    {
        return ($this->url)();
    }
}
