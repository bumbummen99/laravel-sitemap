<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges;
use Spatie\Sitemap\Contracts\Sitemapable;
use Spatie\Sitemap\Tags\Url;

class SitemapTestModel extends Model implements Sitemapable
{
    use TracksSitemapChanges;

    protected $table = 'sitemap_test_models';

    protected $guarded = [];

    /** @return list<Url> */
    public function toSitemapTag(): Url|string|array
    {
        return [
            Url::create('https://example.test/blog/'.(string) $this->getKey())
                ->addAlternate('https://fr.example.test/blog/'.(string) $this->getKey(), 'fr')
                ->addImage('https://example.test/images/'.(string) $this->getKey().'.jpg')
                ->addVideo(
                    'https://example.test/videos/'.(string) $this->getKey().'.jpg',
                    'Post '.(string) $this->getKey(),
                    'A test post',
                    'https://example.test/videos/'.(string) $this->getKey().'.mp4',
                ),
        ];
    }
}
