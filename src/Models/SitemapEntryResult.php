<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $entry_key
 * @property int $source_version
 * @property int $full_version
 * @property string|null $last_modified_at
 * @property string $url_data
 */
class SitemapEntryResult extends Model
{
    protected $table = 'sitemap_entry_results';

    protected $primaryKey = 'entry_key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;
}
