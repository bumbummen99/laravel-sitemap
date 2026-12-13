<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Sitemap\Tags\Url;

class MediaPost extends SitemapTestModel implements HasMedia
{
    use InteractsWithMedia;

    public function toSitemapTag(): Url|string|array
    {
        $url = Url::create('https://example.test/blog/'.(string) $this->getKey());

        foreach ($this->getMedia() as $media) {
            $url->addImage('https://example.test/media/'.$media->file_name);
        }

        return $url;
    }
}
