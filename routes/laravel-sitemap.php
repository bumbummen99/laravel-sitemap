<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SkyRaptor\LaravelSitemap\Http\Controllers\SitemapController;

Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('sitemap_{index}.xml', [SitemapController::class, 'chunk'])
    ->whereNumber('index')
    ->name('sitemap.chunk');
