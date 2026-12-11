<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Tests\Fixtures;

use SkyRaptor\LaravelSitemap\Concerns\TracksFilamentReordering;

class TrackedFilamentReorderPage extends FilamentReorderPage
{
    use TracksFilamentReordering;
}
