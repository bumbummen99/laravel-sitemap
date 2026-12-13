<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use SkyRaptor\LaravelSitemap\Enums\GenerationMode;
use SkyRaptor\LaravelSitemap\Http\SitemapCachePolicy;
use SkyRaptor\LaravelSitemap\Jobs\GenerateSitemap;
use SkyRaptor\LaravelSitemap\Models\SitemapChange;
use SkyRaptor\LaravelSitemap\Services\PublishedFile;
use SkyRaptor\LaravelSitemap\Services\SitemapGenerator;
use SkyRaptor\LaravelSitemap\Services\SitemapReader;
use SkyRaptor\LaravelSitemap\Services\SitemapSnapshotCache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SitemapController
{
    public function __construct(
        private readonly SitemapReader $reader,
        private readonly SitemapGenerator $generator,
        private readonly SitemapSnapshotCache $cache,
    ) {}

    public function __invoke(Request $request): Response
    {
        return $this->serve($request, 'sitemap.xml');
    }

    public function chunk(Request $request, string $index): Response
    {
        return $this->serve($request, "sitemap_{$index}.xml");
    }

    public function group(Request $request, string $name): Response
    {
        return $this->serve($request, "sitemap-{$name}.xml");
    }

    private function serve(Request $request, string $filename): Response
    {
        $cachePolicy = SitemapCachePolicy::fromConfiguration();

        try {
            $file = GenerationMode::fromConfiguration() === GenerationMode::Request
                ? $this->generatedIfStale($filename)
                : $this->publishedOrQueued($filename);
        } catch (LockTimeoutException) {
            return $this->unavailable($cachePolicy, 5);
        }

        if ($file === null) {
            return $this->unavailable($cachePolicy);
        }

        if ($file->stream === null) {
            return $cachePolicy->uncacheable(response('', Response::HTTP_NOT_FOUND));
        }

        return $cachePolicy->published(
            new StreamedResponse($file->stream->send(...), Response::HTTP_OK, ['Content-Type' => 'application/xml']),
            $file->stream->hash(),
            $request,
            $file->updatePending,
        );
    }

    private function unavailable(SitemapCachePolicy $cachePolicy, int $retryAfter = 60): Response
    {
        return $cachePolicy->uncacheable(
            response('Sitemap is temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE)
                ->header('Retry-After', (string) $retryAfter),
        );
    }

    /**
     * Serve the published sitemap; warm reads need no database. When reading from the database, also queue
     * a rebuild if there is no sitemap yet or pending work, unless a build is already on its way.
     */
    private function publishedOrQueued(string $filename): ?PublishedFile
    {
        $file = $this->reader->cached($filename);

        if ($file !== null) {
            return $file;
        }

        $file = $this->reader->stored($filename);

        if ($file !== null && ! SitemapChange::hasPending()) {
            return $file;
        }

        if ($this->cache->requestBuild(GenerateSitemap::holdSeconds())) {
            GenerateSitemap::dispatch()->afterCommit();
        }

        return $file?->withUpdatePending(true);
    }

    /**
     * Bring the sitemap up to date before serving it. While another build runs, or if this one
     * fails, serve the last published sitemap.
     */
    private function generatedIfStale(string $filename): ?PublishedFile
    {
        $state = $this->requestState();

        if ($state === null || ! $state['pending']) {
            $file = $this->reader->published($filename, $state['revision'] ?? null);

            if ($file !== null) {
                return $file;
            }
        }

        $files = $this->generator->tryGenerate();

        if ($files === null) {
            return $this->reader->published($filename)?->withUpdatePending(true);
        }

        // A build loads only the files it changed; the others are read from the publication.
        $file = $files->stream($filename) === null && in_array($filename, $files->names(), true)
            ? $this->reader->published($filename)
            : PublishedFile::from($files, $filename);

        // One build takes a bounded share of the changes; more may be waiting for the next one.
        return ($this->requestState()['pending'] ?? true) ? $file?->withUpdatePending(true) : $file;
    }

    /** @return array{pending: bool, revision: int|null}|null */
    private function requestState(): ?array
    {
        try {
            return SitemapChange::requestState();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
