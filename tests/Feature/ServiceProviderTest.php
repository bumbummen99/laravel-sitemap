<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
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
    $tables = [
        'sitemap_page_modifications',
        'sitemap_changes',
        'sitemap_urls',
        'sitemap_segments',
        'sitemap_builds',
        'sitemap_build_entries',
        'sitemap_build_chunks',
        'sitemap_build_keys',
        'sitemap_staged_urls',
        'sitemap_published_files',
        'sitemap_snapshots',
        'sitemap_deployment',
        'sitemap_entry_fingerprints',
        'sitemap_artifact_states',
        'sitemap_media_usages',
    ];

    $this->artisan('migrate')->assertSuccessful();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $this->artisan('migrate:rollback')->assertSuccessful();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }
});
