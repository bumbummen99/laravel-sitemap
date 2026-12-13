<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use SkyRaptor\LaravelSitemap\Contracts\UsesSitemapMedia;
use Spatie\Sitemap\Tags\Url;

/** A blog post with a library item thumbnail and library items embedded in its content. */
class Article extends SitemapTestModel implements UsesSitemapMedia
{
    use SoftDeletes;

    protected $table = 'articles';

    /** @return BelongsTo<LibraryItem, $this> */
    public function thumbnail(): BelongsTo
    {
        return $this->belongsTo(LibraryItem::class);
    }

    /** @return BelongsToMany<LibraryItem, $this> */
    public function libraryItems(): BelongsToMany
    {
        return $this->belongsToMany(LibraryItem::class);
    }

    public function sitemapMediaUsage(): array
    {
        return [LibraryItem::class => [...$this->itemKeys(), ...$this->libraryItems->modelKeys()]];
    }

    public function toSitemapTag(): Url|string|array
    {
        $url = Url::create('https://example.test/articles/'.(string) $this->getKey());

        foreach (LibraryItem::query()->whereKey($this->itemKeys())->get() as $item) {
            foreach ($item->getMedia() as $media) {
                $url->addImage('https://example.test/media/'.$media->file_name);
            }
        }

        return $url;
    }

    /** @return list<int|string> */
    private function itemKeys(): array
    {
        $thumbnail = $this->getAttribute('thumbnail_id');

        return [...(is_int($thumbnail) || is_string($thumbnail) ? [$thumbnail] : []), ...$this->contentItemKeys()];
    }

    /** @return list<string> */
    private function contentItemKeys(): array
    {
        $content = $this->getAttribute('content');
        preg_match_all('/<img data-id="(\d+)">/', is_string($content) ? $content : '', $matches);

        return $matches[1];
    }
}
