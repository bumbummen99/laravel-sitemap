<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SkyRaptor\LaravelSitemap\Services\LaravelSitemap;

it('resolves the singleton', function () {
    expect(app(LaravelSitemap::class))->toBeInstanceOf(LaravelSitemap::class);
});

it('returns the same instance from the container', function () {
    expect(app(LaravelSitemap::class))->toBe(app(LaravelSitemap::class));
});

it('merges the package config', function () {
    expect(config('laravel-sitemap.cache_store'))->toBe('redis');
});

it('registers the artisan command', function () {
    expect(Artisan::all())->toHaveKey('sitemap:generate');
});

it('creates the sitemap tables on migrate and removes them on rollback', function (): void {
    $options = [
        '--path' => __DIR__.'/../../database/migrations',
        '--realpath' => true,
    ];
    $tables = [
        'sitemap_page_modifications',
        'sitemap_rebuilds',
        'sitemap_entry_results',
        'sitemap_entry_result_candidates',
        'sitemap_snapshots',
        'sitemap_entry_chunks',
        'sitemap_changes',
    ];

    $this->artisan('migrate', $options)->assertSuccessful();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $this->artisan('migrate:rollback', $options)->assertSuccessful();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
});

it('turns a pending counter request into a full rebuild when upgrading to the change log', function (): void {
    $options = [
        '--path' => __DIR__.'/../../database/migrations',
        '--realpath' => true,
    ];
    $this->artisan('migrate', $options)->assertSuccessful();
    $this->artisan('migrate:rollback', [...$options, '--step' => 1])->assertSuccessful();
    DB::table('sitemap_rebuilds')->insert(['id' => 1, 'requested_version' => 3, 'completed_version' => 2, 'full_version' => 0]);

    $this->artisan('migrate', $options)->assertSuccessful();

    expect(DB::table('sitemap_changes')->get(['page', 'full'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['page' => null, 'full' => 1]])
        ->and(Schema::getColumnListing('sitemap_rebuilds'))->toBe(['id']);
});
