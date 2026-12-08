<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use SkyRaptor\LaravelSitemap\Concerns\TracksSitemapChanges;

class SitemapTestModel extends Model
{
    use TracksSitemapChanges;

    protected $table = 'sitemap_test_models';

    protected $guarded = [];
}
