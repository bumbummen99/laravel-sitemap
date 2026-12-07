<?php

declare(strict_types=1);

namespace LaravelSitemap\LaravelSitemap\Console\Commands;

use Illuminate\Console\Command;

class LaravelSitemapCommand extends Command
{
    /**
     * The command signature.
     */
    protected $signature = 'laravel-sitemap:placeholder';

    /**
     * The command description.
     */
    protected $description = 'Placeholder Artisan command shipped by the package laravel-sitemap.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->line('LaravelSitemap placeholder command executed.');

        return self::SUCCESS;
    }
}
