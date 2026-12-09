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
            $table->unsignedBigInteger('requested_version')->default(0);
            $table->unsignedBigInteger('completed_version')->default(0);
            $table->unsignedBigInteger('full_version')->default(0);
        });

        Schema::create('sitemap_entry_results', function (Blueprint $table): void {
            $table->string('entry_key', 64)->primary();
            $table->unsignedBigInteger('source_version')->default(0);
            $table->string('last_modified_at', 40);
            $table->longText('url_data');
        });

        Schema::create('sitemap_entry_result_candidates', function (Blueprint $table): void {
            $table->unsignedBigInteger('requested_version');
            $table->unsignedBigInteger('full_version');
            $table->string('entry_key', 64);
            $table->unsignedBigInteger('source_version');
            $table->string('last_modified_at', 40);
            $table->longText('url_data');
            $table->primary(['requested_version', 'entry_key']);
        });

        Schema::create('sitemap_snapshots', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('entry_keys');
            $table->longText('render_options');
            $table->unsignedBigInteger('full_version')->default(0);
            $table->unsignedBigInteger('revision')->default(0);
        });

        Schema::create('sitemap_deployments', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('deployed_at', 40);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_deployments');
        Schema::dropIfExists('sitemap_snapshots');
        Schema::dropIfExists('sitemap_entry_result_candidates');
        Schema::dropIfExists('sitemap_entry_results');
        Schema::dropIfExists('sitemap_rebuilds');
        Schema::dropIfExists('sitemap_page_modifications');
    }
};
