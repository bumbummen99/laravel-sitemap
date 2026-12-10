<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * @internal URLs rendered for one claimed batch of changes, kept apart from the published URLs
 * until the build commits, so a retried build or parallel render jobs never render them twice.
 *
 * @phpstan-import-type RenderedUrl from SitemapRenderer
 */
class StagedUrls
{
    private const int WRITE_BATCH_SIZE = 500;

    public function __construct(private readonly DatabaseManager $database) {}

    /**
     * Write the rendered URLs without holding any lock, then record their scope while $current
     * confirms that no build published meanwhile. Unrecorded rows are removed.
     *
     * @param  iterable<RenderedUrl>  $urls
     * @param  Closure(): bool  $current  Runs inside the recording transaction.
     * @return bool Whether the URLs were staged; false when a build published or another process staged the entry first.
     */
    public function stage(Connection $connection, string $capture, string $entryKey, RenderScope $scope, iterable $urls, Closure $current): bool
    {
        $stage = bin2hex(random_bytes(16));
        $rows = [];

        try {
            foreach ($urls as $url) {
                $rows[] = ['stage' => $stage, ...$url];

                if (count($rows) === self::WRITE_BATCH_SIZE) {
                    $connection->table('sitemap_staged_urls')->insert($rows);
                    $rows = [];
                }
            }

            if ($rows !== []) {
                $connection->table('sitemap_staged_urls')->insert($rows);
            }

            $staged = $connection->transaction(function () use ($connection, $capture, $entryKey, $scope, $stage, $current): bool {
                if (! $current() || $connection->table('sitemap_staged_scopes')->where('capture', $capture)->where('entry_key', $entryKey)->exists()) {
                    return false;
                }

                foreach (array_chunk($scope->keys ?? [null], self::WRITE_BATCH_SIZE) as $keys) {
                    $connection->table('sitemap_staged_scopes')->insert(array_map(
                        static fn (?string $key): array => ['capture' => $capture, 'entry_key' => $entryKey, 'stage' => $stage, 'item_key' => $key],
                        $keys,
                    ));
                }

                return true;
            });
        } catch (Throwable $exception) {
            $this->discardStage($connection, $stage);

            throw $exception;
        }

        if (! $staged) {
            $this->discardStage($connection, $stage);
        }

        return $staged;
    }

    /** @return array<string, true> The entries already staged for the batch. */
    public function stagedEntryKeys(string $capture): array
    {
        $entryKeys = $this->database->connection()->table('sitemap_staged_scopes')->useWritePdo()
            ->where('capture', $capture)->distinct()->pluck('entry_key');

        return array_fill_keys(array_map(strval(...), $entryKeys->all()), true);
    }

    /**
     * The staged scopes of the batch by entry.
     *
     * @return array<string, array{stage: string, scope: RenderScope}>
     */
    public function scopes(Connection $connection, string $capture): array
    {
        $keys = [];
        $stages = [];

        foreach ($connection->table('sitemap_staged_scopes')->where('capture', $capture)
            ->lazyById(self::WRITE_BATCH_SIZE) as $scope) {
            $entryKey = (string) $scope->entry_key;
            $stages[$entryKey] = (string) $scope->stage;

            if ($scope->item_key === null) {
                $keys[$entryKey] = null;
            } elseif (! array_key_exists($entryKey, $keys) || $keys[$entryKey] !== null) {
                $keys[$entryKey][] = (string) $scope->item_key;
            }
        }

        $scopes = [];

        foreach ($stages as $entryKey => $stage) {
            $scopes[$entryKey] = [
                'stage' => $stage,
                'scope' => $keys[$entryKey] === null ? RenderScope::whole() : RenderScope::items($keys[$entryKey]),
            ];
        }

        return $scopes;
    }

    /** Remove every staged URL. A commit makes all other stagings stale, including those of killed processes. */
    public function discard(Connection $connection): void
    {
        $connection->table('sitemap_staged_scopes')->delete();
        $connection->table('sitemap_staged_urls')->delete();
    }

    private function discardStage(Connection $connection, string $stage): void
    {
        $connection->table('sitemap_staged_urls')->where('stage', $stage)->delete();
    }
}
