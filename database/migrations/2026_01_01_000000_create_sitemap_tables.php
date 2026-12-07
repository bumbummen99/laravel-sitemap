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
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_rebuilds');
        Schema::dropIfExists('sitemap_page_modifications');
    }
};
