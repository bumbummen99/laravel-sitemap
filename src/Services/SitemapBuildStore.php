<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use SkyRaptor\LaravelSitemap\Enums\BuildStep;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use stdClass;

/**
 * @internal Persists the build in progress. At most one exists; every step locks its row, so steps
 * of the same build never overlap, even when two processes resume it at once.
 */
class SitemapBuildStore
{
    private const int ID = 1;

    private const int WRITE_BATCH_SIZE = 500;

    public function __construct(private readonly DatabaseManager $database) {}

    public function current(): ?SitemapBuild
    {
        $row = $this->database->connection()->table('sitemap_builds')->useWritePdo()->find(self::ID);

        return $row instanceof stdClass ? SitemapBuild::fromRow($row) : null;
    }

    /**
     * Lock the build within the caller's transaction; null when it is no longer in progress. A
     * shared lock lets renders run in parallel while keeping steps from advancing the build.
     */
    public function lock(Connection $connection, string $build, bool $shared = false): ?SitemapBuild
    {
        $query = $connection->table('sitemap_builds')->useWritePdo()->where('id', self::ID)->where('build', $build);
        $row = ($shared ? $query->sharedLock() : $query->lockForUpdate())->first();

        return $row instanceof stdClass ? SitemapBuild::fromRow($row) : null;
    }

    /**
     * Start a build of the given plan unless another one started first.
     *
     * @param  non-empty-list<string>  $entryKeys
     * @param  list<string>  $removedEntryKeys
     * @param  array<string, RenderScope>  $pending  What to render of each outdated entry.
     */
    public function start(
        Connection $connection,
        string $capture,
        ?int $revision,
        array $entryKeys,
        SitemapRenderOptions $options,
        array $removedEntryKeys,
        bool $relayout,
        ?string $changeMarker,
        array $pending,
    ): ?SitemapBuild {
        return $connection->transaction(function () use ($connection, $capture, $revision, $entryKeys, $options, $removedEntryKeys, $relayout, $changeMarker, $pending): ?SitemapBuild {
            $snapshot = SitemapSnapshot::row($entryKeys, $options, 0);
            $started = $connection->table('sitemap_builds')->insertOrIgnore([
                'id' => self::ID,
                'build' => bin2hex(random_bytes(16)),
                'capture' => $capture,
                'revision' => $revision,
                'entry_keys' => $snapshot['entry_keys'],
                'render_options' => $snapshot['render_options'],
                'removed_entry_keys' => json_encode($removedEntryKeys, JSON_THROW_ON_ERROR),
                'relayout' => $relayout,
                'change_marker' => $changeMarker,
                'step' => BuildStep::Render->value,
            ]);

            if ($started !== 1) {
                return null;
            }

            foreach ($pending as $entryKey => $scope) {
                $connection->table('sitemap_build_entries')->insert(['entry_key' => $entryKey, 'whole' => $scope->isWhole()]);

                foreach (array_chunk($scope->keys ?? [], self::WRITE_BATCH_SIZE) as $keys) {
                    $connection->table('sitemap_build_keys')->insert(array_map(
                        static fn (string $key): array => ['entry_key' => $entryKey, 'item_key' => $key],
                        $keys,
                    ));
                }
            }

            $row = $connection->table('sitemap_builds')->useWritePdo()->find(self::ID);

            return $row instanceof stdClass ? SitemapBuild::fromRow($row) : null;
        });
    }

    /** Record the next position of the locked build. */
    public function advance(Connection $connection, BuildStep $step, ?string $entryKey = null, int $cursor = 0): void
    {
        $connection->table('sitemap_builds')->where('id', self::ID)
            ->update(['step' => $step->value, 'entry_key' => $entryKey, 'cursor' => $cursor]);
    }

    /** Record that a child sitemap changed, and the publication holding the files assembled so far. */
    public function markChanged(Connection $connection, ?PublicationId $publication): void
    {
        $connection->table('sitemap_builds')->where('id', self::ID)
            ->update(['changed' => true, 'publication' => $publication?->value]);
    }

    /** Remove the locked build once it published. */
    public function finish(Connection $connection): void
    {
        $connection->table('sitemap_build_keys')->delete();
        $connection->table('sitemap_build_entries')->delete();
        $connection->table('sitemap_builds')->where('id', self::ID)->delete();
    }

    /** @return array<string, bool> Whether each outdated entry not rendered yet renders as a whole, by key. */
    public function unrenderedEntries(?Connection $connection = null): array
    {
        return ($connection ?? $this->database->connection())->table('sitemap_build_entries')->useWritePdo()
            ->where('rendered', false)->orderBy('entry_key')->pluck('whole', 'entry_key')
            ->map(static fn (mixed $whole): bool => (bool) $whole)->all();
    }

    /** Whether the build renders the entry as a whole, rather than some of its models. */
    public function isWhole(Connection $connection, string $entryKey): bool
    {
        return (bool) $connection->table('sitemap_build_entries')->where('entry_key', $entryKey)->value('whole');
    }

    /** @return list<string> Every outdated entry, in the order the build applies them. */
    public function outdatedEntries(Connection $connection): array
    {
        return array_values(array_map(strval(...), $connection->table('sitemap_build_entries')->orderBy('entry_key')->pluck('entry_key')->all()));
    }

    /**
     * How far the entry is rendered, optionally locked within the caller's transaction.
     *
     * @return array{whole: bool, cursor: string|null, rendered: bool}|null
     */
    public function renderProgress(Connection $connection, string $entryKey, bool $lock = false): ?array
    {
        $row = $connection->table('sitemap_build_entries')->useWritePdo()->where('entry_key', $entryKey)
            ->when($lock, static fn (QueryBuilder $query): QueryBuilder => $query->lockForUpdate())->first();

        return $row === null ? null : [
            'whole' => (bool) $row->whole,
            'cursor' => $row->cursor === null ? null : (string) $row->cursor,
            'rendered' => (bool) $row->rendered,
        ];
    }

    public function saveRenderProgress(Connection $connection, string $entryKey, ?string $cursor, bool $rendered): void
    {
        $connection->table('sitemap_build_entries')->where('entry_key', $entryKey)
            ->update(['cursor' => $cursor, 'rendered' => $rendered]);
    }

    /**
     * The next models of the entry to re-render.
     *
     * @return array<int, string> Item keys by row ID.
     */
    public function keys(Connection $connection, string $entryKey, int $afterId, int $limit): array
    {
        return $connection->table('sitemap_build_keys')->useWritePdo()
            ->where('entry_key', $entryKey)->where('id', '>', $afterId)
            ->orderBy('id')->limit($limit)->pluck('item_key', 'id')
            ->map(strval(...))->all();
    }

    /** Whether the stored URLs may differ from the published sitemap, while the snapshot lock is held. */
    public function changesStoredUrls(Connection $connection): bool
    {
        $step = $connection->table('sitemap_builds')->useWritePdo()->where('id', self::ID)->value('step');

        return is_string($step) && BuildStep::from($step)->changesStoredUrls();
    }
}
