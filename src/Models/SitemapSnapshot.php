<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $entry_keys
 * @property string $render_options
 * @property int $full_version
 */
class SitemapSnapshot extends Model
{
    protected $table = 'sitemap_snapshots';

    public $timestamps = false;
}
