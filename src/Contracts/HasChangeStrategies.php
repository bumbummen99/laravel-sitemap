<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Contracts;

/** An entry declaring what its URLs depend on, so the package knows when to re-render it. */
interface HasChangeStrategies extends SitemapEntry
{
    /** @return list<ChangeStrategy> */
    public function changeStrategies(): array;
}
