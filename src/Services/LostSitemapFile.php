<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use RuntimeException;

/** @internal A published file is missing or damaged on the disk, e.g. after restoring a database backup without the disk. */
final class LostSitemapFile extends RuntimeException {}
