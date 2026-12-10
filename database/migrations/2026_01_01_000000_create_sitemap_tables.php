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
            $table->boolean('full')->default(false);
            // How many recorded changes this row stands for once compacted.
            $table->unsignedBigInteger('weight')->default(1);
            $table->timestamp('changed_at');
            $table->index('page');
            $table->index(['full', 'id']);
        });

        Schema::create('sitemap_entry_results', function (Blueprint $table): void {
            $table->string('entry_key', 64)->primary();
            $table->unsignedBigInteger('source_version')->default(0);
            $table->string('last_modified_at', 40)->nullable();
            $table->char('data_id', 32);
            $table->unsignedInteger('data_chunks');
            $table->char('data_hash', 32);
        });

        Schema::create('sitemap_entry_result_candidates', function (Blueprint $table): void {
            $table->char('capture', 32);
            $table->unsignedBigInteger('full_version');
            $table->string('entry_key', 64);
            $table->unsignedBigInteger('source_version');
            $table->string('last_modified_at', 40)->nullable();
            $table->char('data_id', 32);
            $table->unsignedInteger('data_chunks');
            $table->char('data_hash', 32);
            $table->primary(['capture', 'entry_key']);
        });

        // Entry records in bounded, optionally gzipped and base64-encoded chunks, referenced by data_id.
        Schema::create('sitemap_entry_chunks', function (Blueprint $table): void {
            $table->char('data_id', 32);
            $table->unsignedInteger('position');
            $table->boolean('compressed');
            $table->longText('data');
            $table->primary(['data_id', 'position']);
        });

        Schema::create('sitemap_snapshots', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('entry_keys');
            $table->longText('render_options');
            $table->unsignedBigInteger('full_version')->default(0);
            $table->unsignedBigInteger('revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_snapshots');
        Schema::dropIfExists('sitemap_entry_chunks');
        Schema::dropIfExists('sitemap_entry_result_candidates');
        Schema::dropIfExists('sitemap_entry_results');
        Schema::dropIfExists('sitemap_changes');
        Schema::dropIfExists('sitemap_rebuilds');
        Schema::dropIfExists('sitemap_page_modifications');
    }
};
