<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sitemap_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('page')->nullable();
            $table->boolean('full')->default(false);
            $table->timestamp('changed_at');
            $table->index('page');
        });

        // The counter row does not know which pages a pending request covered, so rebuild everything.
        if (DB::table('sitemap_rebuilds')->whereColumn('requested_version', '>', 'completed_version')->exists()) {
            DB::table('sitemap_changes')->insert(['page' => null, 'full' => true, 'changed_at' => now()]);
        }

        Schema::table('sitemap_rebuilds', function (Blueprint $table): void {
            $table->dropColumn(['requested_version', 'completed_version', 'full_version']);
        });
    }

    public function down(): void
    {
        Schema::table('sitemap_rebuilds', function (Blueprint $table): void {
            $table->unsignedBigInteger('requested_version')->default(0);
            $table->unsignedBigInteger('completed_version')->default(0);
            $table->unsignedBigInteger('full_version')->default(0);
        });

        $pending = DB::table('sitemap_changes')->exists();
        Schema::dropIfExists('sitemap_changes');

        if ($pending) {
            DB::table('sitemap_rebuilds')->updateOrInsert(['id' => 1], ['requested_version' => 1]);
        }
    }
};
