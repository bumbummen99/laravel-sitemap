<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;

/** Index of the media owner keys each record shows, maintained from UsesSitemapMedia. */
class SitemapMediaUsage extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
