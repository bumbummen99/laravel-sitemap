<?php

declare(strict_types=1);

return [

    'entries' => [],

    // 'queue' rebuilds on a worker; 'request' rebuilds in the next sitemap request;
    // 'auto' uses 'request' when the default queue connection is sync.
    'generation' => 'auto',

    'cache_store' => 'redis',

    'stylesheet_url' => null,

    'max_tags_per_sitemap' => 50000,

    'max_bytes_per_sitemap' => 50_000_000,

    'settings_integration' => false,

];
