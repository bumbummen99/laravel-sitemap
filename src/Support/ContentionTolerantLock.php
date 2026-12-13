<?php

declare(strict_types=1);

namespace SkyRaptor\LaravelSitemap\Support;

use Illuminate\Cache\DatabaseLock;
use Illuminate\Cache\Lock;
use Illuminate\Database\DetectsConcurrencyErrors;
use Throwable;

/**
 * @internal Counts a deadlock or lock wait timeout while acquiring as contention, so blocking
 * callers try again instead of failing, and retries releasing. Laravel's database lock can hit
 * both when many processes contend for one lock, such as every request trying to build at once.
 */
final class ContentionTolerantLock extends Lock
{
    use DetectsConcurrencyErrors;

    private const int RELEASE_ATTEMPTS = 3;

    public function __construct(private readonly DatabaseLock $lock)
    {
        parent::__construct($lock->name, $lock->seconds, $lock->owner());
    }

    public function acquire(): bool
    {
        try {
            return (bool) $this->lock->acquire();
        } catch (Throwable $exception) {
            if ($this->causedByConcurrencyError($exception)) {
                return false;
            }

            throw $exception;
        }
    }

    public function release(): bool
    {
        return (bool) $this->retry(fn (): bool => (bool) $this->lock->release());
    }

    public function forceRelease(): void
    {
        $this->retry(fn () => $this->lock->forceRelease());
    }

    protected function getCurrentOwner(): ?string
    {
        return $this->lock->getCurrentOwner();
    }

    private function retry(callable $callback): mixed
    {
        return retry(self::RELEASE_ATTEMPTS, $callback, $this->sleepMilliseconds, $this->causedByConcurrencyError(...));
    }
}
