<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Jobs;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SkyRaptor\LaravelSitemap\Entries\SitemapEntrySource;
use SkyRaptor\LaravelSitemap\Models\PageModification;
use SkyRaptor\LaravelSitemap\Models\SitemapEntryResult;
use SkyRaptor\LaravelSitemap\Models\SitemapRebuild;
use SkyRaptor\LaravelSitemap\Models\SitemapSnapshot;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;
use SkyRaptor\LaravelSitemap\Services\SitemapRenderer;

class GenerateSitemap implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const string CACHE_KEY = 'sitemap.xml';

    private const int DATABASE_BATCH_SIZE = 500;

    public int $uniqueFor = 300;

    public int $timeout = 90;

    public int $backoff = 10;

    public int $tries = 15;

    public function handle(): void
    {
        $cache = Cache::store(config('laravel-sitemap.cache_store'));
        $store = $cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The sitemap cache store does not support locks.');
        }

        $store->lock('sitemap:generate', 120)->block(1, function () use ($cache): void {
            $database = DB::connection();
            $requestedVersion = SitemapRebuild::query()->useWritePdo()->whereKey(1)->value('requested_version') ?? 0;
            $fullVersion = SitemapRebuild::query()->useWritePdo()->whereKey(1)->value('full_version') ?? 0;
            $renderer = app(SitemapRenderer::class);
            $renderOptions = $renderer->renderOptions();
            /** @var array<string, SitemapEntrySource> $entriesByKey */
            $entriesByKey = [];

            foreach (app(LaravelSitemap::class)->entries() as $entry) {
                $entriesByKey[SitemapRenderer::entryKey($entry)] ??= $entry;
            }

            $entryKeys = array_keys($entriesByKey);
            $pages = array_values(array_unique(array_filter(array_map(
                static fn (SitemapEntrySource $entry): ?string => $entry::MODIFICATION_PAGE,
                $entriesByKey,
            ))));
            $pageVersions = collect();

            foreach (array_chunk($pages, self::DATABASE_BATCH_SIZE) as $pageBatch) {
                $pageVersions = $pageVersions->merge(
                    PageModification::query()->useWritePdo()->whereIn('page', $pageBatch)->pluck('cache_version', 'page'),
                );
            }

            $storedResults = collect();

            foreach (array_chunk($entryKeys, self::DATABASE_BATCH_SIZE) as $entryBatch) {
                $storedResults = $storedResults->merge(
                    SitemapEntryResult::query()->useWritePdo()->whereIn('entry_key', $entryBatch)->get(),
                );
            }

            $storedResults = $storedResults->keyBy('entry_key');
            $resultsToPersist = [];

            foreach ($entriesByKey as $entryKey => $entry) {
                $page = $entry::MODIFICATION_PAGE;
                $sourceVersion = $page === null ? 0 : (int) ($pageVersions->get($page) ?? 0);
                $storedResult = $storedResults->get($entryKey);

                if ($storedResult !== null
                    && (int) $storedResult->source_version === $sourceVersion
                    && (int) $storedResult->full_version === $fullVersion) {
                    continue;
                }

                $result = $renderer->renderEntry($entry);
                $resultsToPersist[] = [
                    ...$result,
                    'source_version' => $sourceVersion,
                    'full_version' => $fullVersion,
                ];
            }

            $sitemaps = $database->transaction(function () use (
                $database,
                $entryKeys,
                $fullVersion,
                $renderer,
                $renderOptions,
                $resultsToPersist,
            ): array {
                foreach (array_chunk($resultsToPersist, 50) as $resultBatch) {
                    $database->table('sitemap_entry_results')->upsert(
                        $resultBatch,
                        ['entry_key'],
                        ['source_version', 'full_version', 'last_modified_at', 'url_data'],
                    );
                }

                $snapshot = SitemapSnapshot::query()->whereKey(1)->first();
                $fullRefresh = $snapshot === null || (int) $snapshot->full_version < $fullVersion;

                if ($fullRefresh) {
                    $activeKeys = array_fill_keys($entryKeys, true);
                    $obsoleteKeys = array_values(array_filter(
                        $database->table('sitemap_entry_results')->pluck('entry_key')->all(),
                        static fn (string $entryKey): bool => ! isset($activeKeys[$entryKey]),
                    ));

                    foreach (array_chunk($obsoleteKeys, self::DATABASE_BATCH_SIZE) as $obsoleteBatch) {
                        $database->table('sitemap_entry_results')->whereIn('entry_key', $obsoleteBatch)->delete();
                    }
                }

                $database->table('sitemap_snapshots')->upsert(
                    [[
                        'id' => 1,
                        'entry_keys' => json_encode($entryKeys, JSON_THROW_ON_ERROR),
                        'render_options' => json_encode($renderOptions, JSON_THROW_ON_ERROR),
                        'full_version' => $fullVersion,
                    ]],
                    ['id'],
                    ['entry_keys', 'render_options', 'full_version'],
                );

                $storedResults = collect();

                foreach (array_chunk($entryKeys, self::DATABASE_BATCH_SIZE) as $entryBatch) {
                    $storedResults = $storedResults->merge(
                        SitemapEntryResult::query()->whereIn('entry_key', $entryBatch)->get(),
                    );
                }

                $storedResults = $storedResults->keyBy('entry_key');
                $orderedResults = [];

                foreach ($entryKeys as $entryKey) {
                    $result = $storedResults->get($entryKey);

                    if ($result === null) {
                        throw new RuntimeException("Missing persisted sitemap result for {$entryKey}.");
                    }

                    $orderedResults[] = [
                        'entry_key' => $entryKey,
                        'last_modified_at' => $result->last_modified_at,
                        'url_data' => $result->url_data,
                    ];
                }

                return $renderer->renderResults($orderedResults, $renderOptions);
            });

            if (! $cache->forever(self::CACHE_KEY, $sitemaps)) {
                throw new RuntimeException('Failed to cache the sitemap.');
            }

            SitemapRebuild::query()->whereKey(1)->where('requested_version', $requestedVersion)
                ->update(['completed_version' => $requestedVersion]);
        });
    }
}
