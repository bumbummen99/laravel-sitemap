<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SkyRaptor\LaravelSitemap\Http\Controllers\SitemapController;

Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('sitemap_{index}.xml', [SitemapController::class, 'chunk'])
    ->whereNumber('index')
    ->name('sitemap.chunk');
Route::get('sitemap-{name}.xml', [SitemapController::class, 'group'])
    ->where('name', '[a-z0-9]+(?:-[a-z0-9]+)*(?:_[0-9]+)?')
    ->name('sitemap.group');
