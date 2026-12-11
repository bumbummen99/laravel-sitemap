<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Concerns;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use SkyRaptor\LaravelSitemap\Facades\LaravelSitemap;

/**
 * Records Filament table reordering, which updates rows in bulk without model events.
 *
 * Use it on Filament pages and relation managers with a reorderable table.
 */
trait TracksFilamentReordering
{
    /** @param array<int|string> $order */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        if (! $this->getTable()->isReorderable()) {
            return;
        }

        DB::transaction(function () use ($order, $draggedRecordKey): void {
            parent::reorderTable($order, $draggedRecordKey);
            $this->recordSitemapReordering($order);
        });
    }

    /**
     * Records the reordered models; override to record specific pages instead.
     *
     * @param  array<int|string>  $order
     */
    protected function recordSitemapReordering(array $order): void
    {
        $table = $this->getTable();

        // Tables allowing duplicate pivot records order by pivot key instead of model key.
        $keys = $table->getRelationship() instanceof BelongsToMany && $table->allowsDuplicates() ? null : $order;

        LaravelSitemap::modelsChanged($table->getModel(), $keys);
    }
}
