<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sitemap_page_modifications', function (Blueprint $table): void {
            $table->string('page')->primary();
            $table->timestamp('last_modified_at')->nullable();
            $table->unsignedBigInteger('cache_version')->default(0);
        });

        Schema::create('sitemap_rebuilds', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
        });

        Schema::create('sitemap_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('page')->nullable();
            // The changed model, so a build re-renders only its URLs instead of the whole entry.
            $table->string('model')->nullable();
            $table->string('model_key', 191)->nullable();
            $table->boolean('full')->default(false);
            $table->timestamp('changed_at');
            // The build that claimed this change, or null while it waits for the next build.
            $table->char('batch', 32)->nullable();
            // Covers page version and last modification reads.
            $table->index(['page', 'changed_at']);
        });

        // One row per rendered URL. A build replaces only the rows of the items it rendered.
        Schema::create('sitemap_urls', function (Blueprint $table): void {
            $table->id();
            $table->string('entry_key', 64);
            // The model key the URL was rendered from, or '' for entries rendered as a whole.
            $table->string('item_key', 191);
            $table->char('url_hash', 32);
            $table->longText('xml');
            $table->char('xml_hash', 32);
            $table->unsignedInteger('bytes');
            // The child sitemap listing the URL; -1 for a duplicate of a listed URL, null until placed.
            $table->integer('segment')->nullable();
            $table->index(['entry_key', 'item_key', 'url_hash']);
            $table->index(['entry_key', 'id']);
            $table->index(['segment', 'id']);
            $table->index('url_hash');
        });

        // The published child sitemaps; a build re-assembles only those whose URLs changed.
        Schema::create('sitemap_segments', function (Blueprint $table): void {
            $table->unsignedInteger('segment')->primary();
            $table->unsignedInteger('tags');
            $table->unsignedBigInteger('bytes');
            $table->char('hash', 32);
            $table->unsignedBigInteger('size');
            $table->timestamp('modified_at');
        });

        // What a build or its parallel render jobs rendered for one claimed batch of changes, so a
        // retry reuses it. A scope without item_key covers the whole entry.
        Schema::create('sitemap_staged_scopes', function (Blueprint $table): void {
            $table->id();
            $table->char('capture', 32);
            $table->string('entry_key', 64);
            // The rendered URLs of the entry, written before the scope was recorded.
            $table->char('stage', 32);
            $table->string('item_key', 191)->nullable();
            $table->index(['capture', 'entry_key']);
        });

        Schema::create('sitemap_staged_urls', function (Blueprint $table): void {
            $table->id();
            $table->char('stage', 32);
            $table->string('item_key', 191);
            $table->char('url_hash', 32);
            $table->longText('xml');
            $table->char('xml_hash', 32);
            $table->unsignedInteger('bytes');
            $table->index(['stage', 'item_key', 'url_hash']);
        });

        Schema::create('sitemap_snapshots', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('entry_keys');
            $table->longText('render_options');
            $table->unsignedBigInteger('revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_snapshots');
        Schema::dropIfExists('sitemap_staged_urls');
        Schema::dropIfExists('sitemap_staged_scopes');
        Schema::dropIfExists('sitemap_segments');
        Schema::dropIfExists('sitemap_urls');
        Schema::dropIfExists('sitemap_changes');
        Schema::dropIfExists('sitemap_rebuilds');
        Schema::dropIfExists('sitemap_page_modifications');
    }
};
