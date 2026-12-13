<?php

declare(strict_types=1);

return [
    'entries' => [],

    'shared' => [
        'models' => [],
        'settings' => [],
    ],

    'load_migrations' => true,

    'deployment_baseline' => false,

    // Identifies the deployed code and content, e.g. env('SITEMAP_RELEASE') set to the commit hash.
    // When set, `sitemap:generate --deployment` skips change detection for a release it already
    // synchronized. Leave it null to check every deployment.
    'release' => null,

    // 'queue' rebuilds on a worker; 'request' rebuilds in the next sitemap request;
    // 'auto' uses 'request' when the default queue connection is sync.
    'generation' => 'auto',

    // In queue mode, a saved change queues a build to run this many seconds later. Changes saved
    // meanwhile join that build, so bursts of writes cause at most one build per interval.
    'debounce' => 10,

    // Holds only a small pointer to the active publication, change markers and locks.
    'cache_store' => 'redis',

    // The filesystem disk storing the published XML files, named by content hash under sitemap/.
    // Every server must reach the same disk, e.g. 's3' when running more than one server.
    'disk' => 'local',

    // Each server or container keeps a copy of the active sitemap on local disk, filled from the
    // configured disk on first use, so warm requests read only a small pointer from the cache store.
    // The directory must be writable; null uses storage/framework/sitemap.
    'local_copy_path' => null,

    'stylesheet_url' => null,

    'max_tags_per_sitemap' => 50000,

    'max_bytes_per_sitemap' => 50_000_000,

    // Client and CDN caching for sitemap responses, in seconds. Responses carry an ETag,
    // so clients revalidate with a cheap 304 once max_age expires. Normally a new publication
    // reaches clients within max_age + stale_while_revalidate (two minutes by default).
    'http_cache' => [
        'max_age' => 60,
        'stale_while_revalidate' => 60,
        'stale_if_error' => 86400,
    ],

    'settings_integration' => false,

    // Optional, requires spatie/laravel-medialibrary: the model owning the media, e.g. Post::class,
    // a library model such as Filament Media Library's MediaLibraryItem::class (see the companion package
    // skyraptor/laravel-sitemap-filament-media-library), or a list of owners.
    // A media change re-renders that owner's URLs, records showing it (MediaUsageIndex) and entries
    // with a MediaChanges strategy for the owner.
    'media_owner' => null,
];
