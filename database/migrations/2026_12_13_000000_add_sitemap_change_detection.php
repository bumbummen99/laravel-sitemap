<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        // One row per file a strategy depends on, shared by every entry depending on it.
        Schema::create('sitemap_artifact_states', function (Blueprint $table): void {
            $table->string('artifact', 191)->primary();
            $table->char('fingerprint', 64);
            $table->timestamp('last_modified_at');
        });

        Schema::table('sitemap_deployment', function (Blueprint $table): void {
            $table->char('release', 64)->nullable();
        });

        // Builds no longer stage their files in the cache; readers load them from the disk.
        Schema::table('sitemap_builds', function (Blueprint $table): void {
            $table->dropColumn('publication');
        });

        // Sitemap files move from database chunks to the configured filesystem disk.
        $disk = Storage::disk(config('laravel-sitemap.disk'));
        foreach (DB::table('sitemap_file_chunks')->distinct()->pluck('hash') as $hash) {
            $file = fopen('php://temp', 'w+b') ?: throw new RuntimeException('Unable to open a temporary stream.');
            foreach (DB::table('sitemap_file_chunks')->where('hash', $hash)->lazyById(100, 'chunk')->pluck('data') as $data) {
                fwrite($file, (string) base64_decode((string) $data, true));
            }
            rewind($file);
            $disk->writeStream('sitemap/'.$hash.'.xml', $file) || throw new RuntimeException("Unable to move the sitemap file [{$hash}] to the disk.");
            fclose($file);
        }
        Schema::drop('sitemap_file_chunks');

        // Entries may list their URLs in named groups of child sitemaps, e.g. one per day of posts.
        foreach (['sitemap_urls', 'sitemap_staged_urls'] as $urls) {
            Schema::table($urls, function (Blueprint $table): void {
                $table->string('file_group', 64)->default('');
            });
        }

        // A segment's file is named after its group and its part within the group.
        Schema::table('sitemap_segments', function (Blueprint $table): void {
            $table->string('file_group', 64)->default('');
            $table->unsignedInteger('part')->default(0);
        });
        DB::table('sitemap_segments')->update(['part' => DB::raw('segment')]);
        Schema::table('sitemap_segments', function (Blueprint $table): void {
            $table->unique(['file_group', 'part']);
        });

        // Which records show which media owner's files, e.g. posts embedding library items.
        Schema::create('sitemap_media_usages', function (Blueprint $table): void {
            $table->id();
            $table->string('model', 191);
            $table->string('model_key', 191);
            $table->string('media', 191);
            $table->string('media_key', 191);
            $table->unique(['model', 'model_key', 'media', 'media_key']);
            $table->index(['media', 'media_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_media_usages');

        Schema::table('sitemap_segments', function (Blueprint $table): void {
            $table->dropUnique(['file_group', 'part']);
        });
        Schema::table('sitemap_segments', function (Blueprint $table): void {
            $table->dropColumn(['file_group', 'part']);
        });

        foreach (['sitemap_urls', 'sitemap_staged_urls'] as $urls) {
            Schema::table($urls, function (Blueprint $table): void {
                $table->dropColumn('file_group');
            });
        }

        // The files stay on the disk; the next full build stores them in the database again.
        Schema::create('sitemap_file_chunks', function (Blueprint $table): void {
            $table->char('hash', 32);
            $table->unsignedInteger('chunk');
            $table->longText('data');
            $table->primary(['hash', 'chunk']);
        });

        Schema::table('sitemap_builds', function (Blueprint $table): void {
            $table->string('publication')->nullable();
        });

        Schema::table('sitemap_deployment', function (Blueprint $table): void {
            $table->dropColumn('release');
        });

        Schema::dropIfExists('sitemap_artifact_states');
    }
};
