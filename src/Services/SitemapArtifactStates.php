<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * @internal The observed state of the files deployment strategies depend on. Each file is read at
 * most once per build however many entries depend on it, all stored states are loaded with a
 * single query, and a write happens only for a file whose content changed.
 */
class SitemapArtifactStates
{
    /** @var array<string, array{fingerprint: string, last_modified_at: string}>|null */
    private ?array $states = null;

    /** @var array<string, string> */
    private array $hashes = [];

    public function __construct(private readonly DatabaseManager $database) {}

    /** Forget what this process observed, so the next build reads the current files and states. */
    public function flush(): void
    {
        $this->states = null;
        $this->hashes = [];
    }

    public function hash(string $path): string
    {
        if (isset($this->hashes[$path])) {
            return $this->hashes[$path];
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new LogicException("Sitemap content dependency [{$path}] must be a readable file.");
        }

        $hash = hash_file('sha256', $path);

        if ($hash === false) {
            throw new LogicException("Unable to hash sitemap content dependency [{$path}].");
        }

        return $this->hashes[$path] = $hash;
    }

    /** Record the file's content; a first or changed content is dated with the time it is observed. */
    public function observe(string $path): void
    {
        $artifact = self::artifact($path);
        $fingerprint = $this->hash($path);
        $states = $this->states();

        if (($states[$artifact]['fingerprint'] ?? null) === $fingerprint) {
            return;
        }

        $state = ['fingerprint' => $fingerprint, 'last_modified_at' => CarbonImmutable::now()->toDateTimeString()];

        $this->database->connection()->table('sitemap_artifact_states')->upsert(
            [['artifact' => $artifact, ...$state]],
            ['artifact'],
            ['fingerprint', 'last_modified_at'],
        );

        $this->states[$artifact] = $state;
    }

    public function lastModifiedAt(string $path): ?CarbonImmutable
    {
        $date = $this->states()[self::artifact($path)]['last_modified_at'] ?? null;

        return $date === null ? null : CarbonImmutable::parse($date);
    }

    /** Identifies a file by its path within the application, which stays the same across release directories. */
    public static function artifact(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $normalized = str_replace('\\', '/', $path);

        if (str_starts_with($normalized, $base)) {
            $normalized = substr($normalized, strlen($base));
        }

        return 'file:'.hash('sha256', $normalized);
    }

    /** @return array<string, array{fingerprint: string, last_modified_at: string}> */
    private function states(): array
    {
        if ($this->states !== null) {
            return $this->states;
        }

        $this->states = [];
        $rows = $this->database->connection()->table('sitemap_artifact_states')
            ->useWritePdo()
            ->get(['artifact', 'fingerprint', 'last_modified_at']);

        foreach ($rows as $row) {
            $this->states[(string) $row->artifact] = [
                'fingerprint' => (string) $row->fingerprint,
                'last_modified_at' => (string) $row->last_modified_at,
            ];
        }

        return $this->states;
    }
}
