<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http;

use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lets clients and shared caches (CDNs, reverse proxies) store published sitemap files and
 * revalidate them with a content validator, so repeated crawls rarely reach the application.
 *
 * @internal
 */
final readonly class SitemapCachePolicy
{
    /** @param array{max_age: int, stale_while_revalidate: int, stale_if_error: int} $lifetimes */
    private function __construct(private array $lifetimes) {}

    public static function fromConfiguration(): self
    {
        return new self([
            'max_age' => self::lifetime('max_age', 60),
            'stale_while_revalidate' => self::lifetime('stale_while_revalidate', 60),
            'stale_if_error' => self::lifetime('stale_if_error', 86400),
        ]);
    }

    private static function lifetime(string $directive, int $default): int
    {
        $seconds = config("laravel-sitemap.http_cache.{$directive}", $default);

        if (! is_int($seconds) || $seconds < 0) {
            throw new LogicException("The sitemap HTTP cache {$directive} must be a non-negative integer.");
        }

        return $seconds;
    }

    /**
     * Mark a published file cacheable; a matching conditional request becomes an empty 304. While a
     * newer publication is on its way, clients and CDNs must revalidate on every use instead.
     */
    public function published(Response $response, string $hash, Request $request, bool $updatePending = false): Response
    {
        $response->setCache($updatePending
            ? ['public' => true, 'no_cache' => true, 'stale_if_error' => $this->lifetimes['stale_if_error']]
            : ['public' => true, ...$this->lifetimes]);
        $response->setEtag($hash);
        $notModified = $response->isNotModified($request);

        if ($response instanceof StreamedResponse && ($notModified || $request->isMethod('HEAD'))) {
            $response->setCallback(static function (): void {});
        }

        return $response;
    }

    /** Never let a temporary 503 or a missing child sitemap outlive the next publication. */
    public function uncacheable(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
