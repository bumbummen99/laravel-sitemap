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

    // 'queue' rebuilds on a worker; 'request' rebuilds in the next sitemap request;
    // 'auto' uses 'request' when the default queue connection is sync.
    'generation' => 'auto',

    // In queue mode, a saved change queues a build to run this many seconds later. Changes saved
    // meanwhile join that build, so bursts of writes cause at most one build per interval.
    'debounce' => 10,

    'cache_store' => 'redis',

    // Each server or container keeps a copy of the active sitemap on local disk, so warm requests
    // read only a small pointer from the cache store. A null path uses storage/framework/sitemap.
    'local_copy' => [
        'enabled' => true,
        'path' => null,
    ],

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

    // The Spatie media owner model whose keys entries look up in usesMedia().
    'media_owner' => null,
];
