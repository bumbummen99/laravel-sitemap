<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Random\Randomizer;
use SkyRaptor\LaravelSitemap\Tests\Fixtures\SitemapTestModel;

/*
 * A simulated author: creates, edits, (un)publishes and deletes posts, sometimes several in
 * one transaction, until the test creates the stop file named by SITEMAP_SIMULATION_STOP.
 */

$app = require __DIR__.'/bootstrap.php';
$app->boot();

$stopFile = (string) getenv('SITEMAP_SIMULATION_STOP');
$random = new Randomizer;
$writes = 0;

while (! is_file($stopFile)) {
    DB::transaction(static function () use ($random, &$writes): void {
        for ($write = $random->getInt(1, 3); $write > 0; $write--) {
            $writes++;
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

    usleep($random->getInt(20, 150) * 1000);
}

echo $writes;
