<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sitemap_rebuilds', function (Blueprint $table): void {
            $table->unsignedBigInteger('full_version')->default(0);
        });

        Schema::create('sitemap_entry_results', function (Blueprint $table): void {
            $table->string('entry_key', 64)->primary();
            $table->unsignedBigInteger('source_version')->default(0);
            $table->unsignedBigInteger('full_version')->default(0);
            $table->string('last_modified_at', 40)->nullable();
            $table->longText('url_data');
        });

        Schema::create('sitemap_snapshots', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('entry_keys');
            $table->longText('render_options');
            $table->unsignedBigInteger('full_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_snapshots');
        Schema::dropIfExists('sitemap_entry_results');

        Schema::table('sitemap_rebuilds', function (Blueprint $table): void {
            $table->dropColumn('full_version');
        });
    }
};
