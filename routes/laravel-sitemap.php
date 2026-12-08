<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SkyRaptor\LaravelSitemap\Http\Controllers\SitemapController;

Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
