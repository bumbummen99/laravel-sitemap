<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sitemap_changes', function (Blueprint $table): void {
            // An entry to re-render as a whole without changing any page date.
            $table->string('entry_key', 64)->nullable();
            // A deployment: re-render fixed entries, and entries listing models only if their fingerprint changed.
            $table->boolean('deployment')->default(false);
        });

        Schema::table('sitemap_build_entries', function (Blueprint $table): void {
            // The fingerprint of an entry rendered as a whole, stored once the build publishes.
            $table->char('fingerprint', 64)->nullable();
        });

        // The fingerprint each entry was last rendered as a whole with.
        Schema::create('sitemap_entry_fingerprints', function (Blueprint $table): void {
            $table->string('entry_key', 64)->primary();
            $table->char('fingerprint', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_entry_fingerprints');

        if (Schema::hasTable('sitemap_build_entries')) {
            Schema::table('sitemap_build_entries', function (Blueprint $table): void {
                $table->dropColumn('fingerprint');
            });
        }

        if (Schema::hasTable('sitemap_changes')) {
            Schema::table('sitemap_changes', function (Blueprint $table): void {
                $table->dropColumn(['entry_key', 'deployment']);
            });
        }
    }
};
