<?php

declare(strict_types=1);

use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulatedTraffic;

/*
 * Simulated crawlers: read sitemaps as often as SITEMAP_SIMULATION_USERS users cause reads,
 * with up to SITEMAP_SIMULATION_READ_CONCURRENCY requests in flight, from the frontends listed
 * in the file SITEMAP_SIMULATION_FRONTENDS names, until the test creates the stop file named by
 * SITEMAP_SIMULATION_STOP. Each read fetches an index, then one of the children it lists. Every
 * response must be complete and well formed; a child may be gone only because a newer sitemap
 * replaced its index. Prints a JSON summary.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

$frontendsFile = (string) getenv('SITEMAP_SIMULATION_FRONTENDS');
$rate = SimulatedTraffic::readsPerSecond(SimulatedTraffic::users());
$concurrency = max(1, (int) getenv('SITEMAP_SIMULATION_READ_CONCURRENCY'));
$stopFile = (string) getenv('SITEMAP_SIMULATION_STOP');

$summary = ['reads' => 0, 'requests' => 0, 'served' => 0, 'unavailable' => 0, 'gone' => 0, 'failures' => 0, 'last failures' => []];
/** @var array<string, list<string>|false> Child paths by response body digest, or false when malformed. */
$verified = [];
$served = false;

/** @return list<string>|false The locations a complete, well-formed sitemap document lists. */
$locations = static function (string $body): array|false {
    $document = new DOMDocument;

    if (! @$document->loadXML($body)) {
        return false;
    }

    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
    $locations = [];

    foreach ($xpath->query('/s:sitemapindex/s:sitemap/s:loc | /s:urlset/s:url/s:loc') ?: [] as $node) {
        $locations[] = trim($node->textContent);
    }

    return count($locations) === count(array_unique($locations)) && $locations !== [] ? $locations : false;
};

$multi = curl_multi_init();
$inFlight = [];
$startedAt = microtime(true);

$send = static function (string $url, bool $child) use ($multi, &$inFlight, &$served): void {
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    curl_multi_add_handle($multi, $handle);
    $inFlight[spl_object_id($handle)] = [
        'handle' => $handle,
        'url' => $url,
        'child' => $child,
        'beforeFirstServe' => ! $served,
    ];
};

while (! is_file($stopFile) || $inFlight !== []) {
    $frontends = file($frontendsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

    $due = (int) ((microtime(true) - $startedAt) * $rate);
    while ($frontends !== [] && ! is_file($stopFile) && count($inFlight) < $concurrency && $summary['reads'] < $due) {
        $summary['reads']++;
        $send($frontends[array_rand($frontends)].'/sitemap.xml', false);
    }

    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.01);

    while (($message = curl_multi_info_read($multi)) !== false) {
        $handle = $message['handle'];
        $request = $inFlight[spl_object_id($handle)];
        unset($inFlight[spl_object_id($handle)]);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $body = (string) curl_multi_getcontent($handle);
        curl_multi_remove_handle($multi, $handle);
        $summary['requests']++;

        if (! $request['child'] && $status === 503 && $request['beforeFirstServe']) {
            $summary['unavailable']++;

            continue;
        }

        if ($request['child'] && $status === 404) {
            // The index came from an older publication that had more children.
            $summary['gone']++;

            continue;
        }

        $documents = $status === 200 ? ($verified[hash('xxh128', $body)] ??= $locations($body)) : false;

        if ($documents === false) {
            $summary['failures']++;
            $error = $message['result'] === CURLE_OK ? '' : ': '.curl_strerror($message['result']);
            $summary['last failures'] = array_slice([...$summary['last failures'], "{$request['url']} answered {$status} with ".strlen($body).' bytes'.$error], -5);

            continue;
        }

        $served = true;
        $summary['served']++;

        if (! $request['child'] && str_contains($body, '<sitemapindex')) {
            $frontend = substr($request['url'], 0, -strlen('/sitemap.xml'));
            $send($frontend.parse_url($documents[array_rand($documents)], PHP_URL_PATH), true);
        }
    }
}

echo json_encode($summary);
