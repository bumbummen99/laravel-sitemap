<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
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
