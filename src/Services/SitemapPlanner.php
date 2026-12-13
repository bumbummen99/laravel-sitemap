<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use LogicException;
use SkyRaptor\LaravelSitemap\Contracts\KeyedSitemapEntry;
use SkyRaptor\LaravelSitemap\Contracts\SitemapEntry;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;

/**
 * @internal Decides what the pending changes outdate and starts a build of exactly that. A changed
 * model of an entry that lists models re-renders only that model's URLs; any other change of an
 * entry's page re-renders the entry.
 */
class SitemapPlanner
{
    public function __construct(
        private readonly SitemapEntries $sitemapEntries,
        private readonly SitemapSnapshotStore $snapshots,
        private readonly SitemapSnapshotCache $cache,
        private readonly SitemapBuildStore $builds,
        private readonly SitemapEntryFingerprint $fingerprint,
        private readonly SitemapArtifactStates $artifacts,
        private readonly DurableSitemapFiles $files,
        private readonly SitemapLayout $layout,
    ) {}

    /** The key a build stores an entry's results under, so they survive reordering the configuration. */
    public static function entryKey(string $entryClass): string
    {
        return hash('sha256', $entryClass);
    }

    /**
     * Claim the pending changes and start a build of what they outdate. Hold the generation lock.
     *
     * @throws LogicException When another build is in progress.
     */
    public function start(Connection $connection): SitemapBuild
    {
        // Read before the snapshot: a change noted later stays pending, so it is never marked reflected.
        $changeMarker = $this->cache->changeMarker();
        $changes = SitemapChange::capture();
        $published = $this->snapshots->published();
        $options = SitemapRenderOptions::fromConfiguration();
        $entries = $this->entries();
        $publishedKeys = $published?->entryKeys() ?? [];
        $fingerprints = $changes->deployment ? $this->builds->fingerprints($connection) : [];
        $pending = [];
        $renderedWith = [];
        $this->artifacts->flush();

        foreach ($entries as $entryKey => $entry) {
            $fingerprint = $changes->deployment ? $this->fingerprint->of($entry, synchronizeStrategies: true) : null;
            $whole = $changes->full
                || ! in_array($entryKey, $publishedKeys, true)
                || in_array($entryKey, $changes->entryKeys, true)
                // Entries listing models are skipped unless their code changed, so a deployment never reads every model.
                || ($changes->deployment && (! $entry instanceof KeyedSitemapEntry || ($fingerprints[$entryKey] ?? null) !== $fingerprint));
            $scope = $this->scope($entry, $changes, $whole);

            if ($scope !== null) {
                $pending[$entryKey] = $scope;

                if ($scope->isWhole()) {
                    $renderedWith[$entryKey] = $fingerprint ?? $this->fingerprint->of($entry);
                }
            }
        }

        $build = $this->builds->start(
            $connection,
            $changes->capture(),
            $published?->revision,
            array_keys($entries),
            $options,
            array_values(array_diff($publishedKeys, array_keys($entries))),
            $published !== null && $published->render_options !== SitemapSnapshot::row([], $options, 0)['render_options'],
            $changeMarker,
            $pending,
            $renderedWith,
        ) ?? throw new LogicException('Another sitemap build is in progress.');

        if ($changes->full) {
            $this->repairLostFiles($connection);
        }

        return $build;
    }

    /**
     * Assemble and store the files the disk lost again, e.g. after restoring a database backup
     * without the disk, and publish even if no URL changed, so the index is stored again too.
     */
    private function repairLostFiles(Connection $connection): void
    {
        $lost = $this->files->lost($connection);

        if ($lost !== []) {
            $this->layout->reassemble($connection, $lost);
            $this->builds->markChanged($connection);
        }
    }

    /**
     * The configured entries keyed by class, so stored results survive reordering the configuration.
     *
     * @return non-empty-array<string, SitemapEntry>
     */
    public function entries(): array
    {
        $entries = [];

        foreach ($this->sitemapEntries->all() as $entry) {
            $entries[self::entryKey($entry::class)] ??= $entry;
        }

        return $entries === [] ? throw new LogicException('Configure at least one sitemap entry.') : $entries;
    }

    /** What the changes outdate of the entry, or null when they leave it as published. */
    private function scope(SitemapEntry $entry, SitemapChangeBatch $changes, bool $whole): ?RenderScope
    {
        $page = $entry->modificationPage();

        if ($whole) {
            return RenderScope::whole();
        }

        if ($page === null || ! $changes->changes($page)) {
            return null;
        }

        $models = $changes->changedModels($page);

        if ($models === null || ! $entry instanceof KeyedSitemapEntry) {
            return RenderScope::whole();
        }

        $keys = [];

        foreach ($models as $model => $modelKeys) {
            $outdated = $entry->outdatedItemKeys($model, $modelKeys);

            if ($outdated === null) {
                return RenderScope::whole();
            }

            foreach ($outdated as $key) {
                $key = (string) $key;
                $keys[$key] = true;

                if ($key === '' || strlen($key) > SitemapChanges::MAX_KEY_LENGTH || count($keys) > SitemapChangeBatch::MAX_CHANGES) {
                    return RenderScope::whole();
                }
            }
        }

        return $keys === [] ? null : RenderScope::items(array_map(strval(...), array_keys($keys)));
    }
}
