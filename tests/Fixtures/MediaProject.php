<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class MediaProject extends SitemapTestModel implements HasMedia
{
    use InteractsWithMedia;
}
