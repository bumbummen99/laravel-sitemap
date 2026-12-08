<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Closure;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntry;

class CallbackSitemapEntry extends SitemapEntry
{
    public const ?string MODIFICATION_PAGE = 'callback';

    /** @param Closure(): string $url */
    public function __construct(private Closure $url) {}

    public function getUrl(): string
    {
        return ($this->url)();
    }
}
