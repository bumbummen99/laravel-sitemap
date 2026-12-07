<?php

declare(strict_types=1);

use LaravelSitemap\LaravelSitemap\LaravelSitemap;

it('resolves the singleton', function () {
    expect(app(LaravelSitemap::class))->toBeInstanceOf(LaravelSitemap::class);
});

it('returns the same instance from the container', function () {
    expect(app(LaravelSitemap::class))->toBe(app(LaravelSitemap::class));
});

it('merges the package config', function () {
    expect(config('laravel-sitemap.placeholder'))->toBe('default');
});

it('registers the artisan command', function () {
    $this->artisan('laravel-sitemap:placeholder')
        ->expectsOutputToContain('LaravelSitemap placeholder command executed.')
        ->assertSuccessful();
});
