<?= '<?xml version="1.0" encoding="UTF-8"?>'."\n"; ?>
<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
@foreach ($sitemaps as $sitemap)
    <sitemap>
        <loc>{{ url($sitemap['url']) }}</loc>
@if ($sitemap['lastModified'] !== null)
        <lastmod>{{ $sitemap['lastModified']->format(DATE_ATOM) }}</lastmod>
@endif
    </sitemap>
@endforeach
</sitemapindex>
