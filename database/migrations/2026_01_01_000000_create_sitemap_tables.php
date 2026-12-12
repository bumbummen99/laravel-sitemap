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

        Schema::create('sitemap_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('page')->nullable();
            // The changed model, so a build re-renders only its URLs instead of the whole entry.
            $table->string('model')->nullable();
            $table->string('model_key', 191)->nullable();
            $table->boolean('full')->default(false);
            // An entry to re-render as a whole without changing any page date.
            $table->string('entry_key', 64)->nullable();
            // A deployment: re-render fixed entries, and entries listing models only if their fingerprint changed.
            $table->boolean('deployment')->default(false);
            $table->timestamp('changed_at');
            // The build that claimed this change, or null while it waits for the next build.
            $table->char('batch', 32)->nullable();
            // Covers page version and last modification reads.
            $table->index(['page', 'changed_at']);
            // Covers claimed batches, and finding the pending changes a claimed change supersedes.
            $table->index(['batch', 'page', 'model', 'model_key']);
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

        // The child sitemaps. A build keeps their usage current as URLs move and re-assembles only
        // the dirty ones.
        Schema::create('sitemap_segments', function (Blueprint $table): void {
            $table->unsignedInteger('segment')->primary();
            $table->unsignedInteger('tags');
            $table->unsignedBigInteger('bytes');
            // The published file, or '' until a build assembles the segment for the first time.
            $table->char('hash', 32);
            $table->unsignedBigInteger('size');
            $table->timestamp('modified_at')->nullable();
            $table->boolean('dirty')->default(false);
            $table->index(['dirty', 'segment']);
            $table->index('hash');
        });

        // The published files, so the published sitemap is restored as published at any build step.
        Schema::create('sitemap_published_files', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->char('hash', 32);
            $table->unsignedBigInteger('size');
            $table->index('hash');
        });

        // The content of every published or assembled file, in chunks addressed by the file's hash.
        Schema::create('sitemap_file_chunks', function (Blueprint $table): void {
            $table->char('hash', 32);
            $table->unsignedInteger('chunk');
            // Base64, because a chunk may end within a multibyte character.
            $table->longText('data');
            $table->primary(['hash', 'chunk']);
        });

        // The build in progress: what it renders and its position, so any process resumes it in
        // bounded steps. Its row lock serializes the steps.
        Schema::create('sitemap_builds', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('build', 32);
            // The claimed changes it consumes when it publishes.
            $table->char('capture', 32);
            $table->unsignedBigInteger('revision')->nullable();
            $table->longText('entry_keys');
            $table->longText('render_options');
            $table->longText('removed_entry_keys');
            $table->boolean('relayout');
            $table->string('change_marker')->nullable();
            $table->string('step', 16);
            $table->string('entry_key', 64)->nullable();
            $table->unsignedBigInteger('cursor')->default(0);
            // Holds the files assembled so far, so cache cleanup keeps them until the build publishes.
            $table->string('publication')->nullable();
            $table->boolean('changed')->default(false);
        });

        // What the build renders of each outdated entry, and how far it is split into chunks. An
        // entry is rendered once every chunk is reserved and none is left to stage.
        Schema::create('sitemap_build_entries', function (Blueprint $table): void {
            $table->string('entry_key', 64)->primary();
            // Without keys, the whole entry: its cursor is the last reserved model key.
            $table->boolean('whole');
            $table->text('cursor')->nullable();
            $table->boolean('reserved')->default(false);
            // The fingerprint of an entry rendered as a whole, stored once the build publishes.
            $table->char('fingerprint', 64)->nullable();
        });

        // Chunks of entries being rendered, each by one worker at a time until its lease lapses.
        Schema::create('sitemap_build_chunks', function (Blueprint $table): void {
            $table->id();
            $table->string('entry_key', 64);
            // The models after and up to these keys, or build key IDs; null means unbounded.
            $table->text('after_key')->nullable();
            $table->text('until_key')->nullable();
            $table->unsignedBigInteger('leased_until');
            $table->index(['entry_key', 'leased_until']);
        });

        // The models to re-render of entries that are not rendered as a whole.
        Schema::create('sitemap_build_keys', function (Blueprint $table): void {
            $table->id();
            $table->string('entry_key', 64);
            $table->string('item_key', 191);
            $table->index(['entry_key', 'id']);
        });

        Schema::create('sitemap_staged_urls', function (Blueprint $table): void {
            $table->id();
            $table->string('entry_key', 64);
            $table->string('item_key', 191);
            $table->char('url_hash', 32);
            $table->longText('xml');
            $table->char('xml_hash', 32);
            $table->unsignedInteger('bytes');
            $table->index(['entry_key', 'item_key', 'url_hash']);
            $table->index(['entry_key', 'id']);
        });

        Schema::create('sitemap_snapshots', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('entry_keys');
            $table->longText('render_options');
            $table->unsignedBigInteger('revision')->default(0);
            // The cache publication of the revision, so a lost cache pointer is restored without re-assembly.
            $table->string('publication')->nullable();
        });

        // The fingerprint each entry was last rendered as a whole with.
        Schema::create('sitemap_entry_fingerprints', function (Blueprint $table): void {
            $table->string('entry_key', 64)->primary();
            $table->char('fingerprint', 64);
        });

        Schema::create('sitemap_deployment', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('deployed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_deployment');
        Schema::dropIfExists('sitemap_entry_fingerprints');
        Schema::dropIfExists('sitemap_snapshots');
        Schema::dropIfExists('sitemap_staged_urls');
        Schema::dropIfExists('sitemap_build_chunks');
        Schema::dropIfExists('sitemap_build_keys');
        Schema::dropIfExists('sitemap_build_entries');
        Schema::dropIfExists('sitemap_file_chunks');
        Schema::dropIfExists('sitemap_published_files');
        Schema::dropIfExists('sitemap_builds');
        Schema::dropIfExists('sitemap_segments');
        Schema::dropIfExists('sitemap_urls');
        Schema::dropIfExists('sitemap_changes');
        Schema::dropIfExists('sitemap_page_modifications');
    }
};
