<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Random\Randomizer;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;
use SkyRaptor\LaravelSitemap\Tests\Simulation\SimulatedTraffic;

/*
 * A simulated author: one of SITEMAP_SIMULATION_AUTHORS processes that together write as often
 * as SITEMAP_SIMULATION_USERS users do, with viral spikes. Each request creates, edits,
 * (un)publishes or deletes posts, sometimes several in one transaction, until the test creates
 * the stop file named by SITEMAP_SIMULATION_STOP. Prints a JSON summary.
 */

$app = require __DIR__.'/bootstrap.php';
$app->boot();

$stopFile = (string) getenv('SITEMAP_SIMULATION_STOP');
$rate = SimulatedTraffic::writesPerSecond(SimulatedTraffic::users()) / max(1, (int) getenv('SITEMAP_SIMULATION_AUTHORS'));
$random = new Randomizer;
$summary = ['writes' => 0, 'spikes' => 0];

$request = static function () use ($random, &$summary): void {
    DB::transaction(static function () use ($random, &$summary): void {
        for ($write = $random->getInt(1, 3); $write > 0; $write--) {
            $summary['writes']++;
            $roll = $random->getInt(1, 100);

            if ($roll <= 40) {
                SitemapTestModel::query()->create(['published' => true]);

                continue;
            }

            // The crawl asserts lastmod never regresses, so a post's updated_at must not either: lock
            // the post against concurrent writers, and do not follow the wall clock if it steps back.
            $post = SitemapTestModel::query()->where('id', '>=', $random->getInt(1, (int) SitemapTestModel::query()->max('id')))->lockForUpdate()->first();
            Date::setTestNow($post === null ? null : Date::now()->max($post->updated_at));

            try {
                match (true) {
                    $post === null => null,
                    $roll <= 80 => $post->touch(),
                    $roll <= 92 => $post->update(['published' => ! $post->published]),
                    default => $post->delete(),
                };
            } finally {
                Date::setTestNow();
            }
        }
    }, attempts: 5);
};

$due = 0.0;
$second = -1;
$load = 1;
$startedAt = $last = microtime(true);

while (! is_file($stopFile)) {
    $now = microtime(true);

    if ((int) ($now - $startedAt) !== $second) {
        $second = (int) ($now - $startedAt);
        $load = $random->nextFloat() < SimulatedTraffic::SPIKE_CHANCE ? SimulatedTraffic::SPIKE_FACTOR : 1;
        $summary['spikes'] += $load === 1 ? 0 : 1;
    }

    // A request writes two posts on average.
    $due += $rate * $load * ($now - $last) / 2;
    $last = $now;

    for (; $due >= 1; $due--) {
        $request();
    }

    usleep(10_000);
}

echo json_encode($summary);
