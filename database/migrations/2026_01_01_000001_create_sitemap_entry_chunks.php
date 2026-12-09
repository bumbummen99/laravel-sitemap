<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sitemap_entry_chunks', function (Blueprint $table): void {
            $table->string('entry_id', 32);
            $table->unsignedInteger('position');
            $table->boolean('compressed');
            $table->longText('data');
            $table->primary(['entry_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_entry_chunks');
    }
};
