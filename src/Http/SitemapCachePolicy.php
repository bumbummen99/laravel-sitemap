<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use LogicException;

/**
 * Lets clients and shared caches (CDNs, reverse proxies) store published sitemap files and
 * revalidate them with a content validator, so repeated crawls rarely reach the application.
 *
 * @internal
 */
final readonly class SitemapCachePolicy
{
    private const array DEFAULTS = [
        'max_age' => 60,
        'stale_while_revalidate' => 60,
        'stale_if_error' => 86400,
    ];

    /** @param array{max_age: int, stale_while_revalidate: int, stale_if_error: int} $lifetimes */
    private function __construct(private array $lifetimes) {}

    public static function fromConfiguration(): self
    {
        $lifetimes = [];

        foreach (self::DEFAULTS as $directive => $default) {
            $seconds = config("laravel-sitemap.http_cache.{$directive}", $default);

            if (! is_int($seconds) || $seconds < 0) {
                throw new LogicException("The sitemap HTTP cache {$directive} must be a non-negative integer.");
            }

            $lifetimes[$directive] = $seconds;
        }

        return new self($lifetimes);
    }

    /** Mark a published file cacheable; a matching conditional request becomes an empty 304. */
    public function published(Response $response, string $xml, Request $request): Response
    {
        $response->setCache(['public' => true, ...$this->lifetimes]);
        $response->setEtag(hash('xxh128', $xml));
        $response->isNotModified($request);

        return $response;
    }

    /** Never let a temporary 503 or a missing child sitemap outlive the next publication. */
    public function uncacheable(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
