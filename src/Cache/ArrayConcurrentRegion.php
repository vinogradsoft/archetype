<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ArrayConcurrentRegion extends ArrayRegion implements ConcurrentRegion
{
    public function __construct(
        ArrayCacheStore $store,
        string $name,
        string $kind,
        string $namespace = 'archetype:l2',
        private readonly int $lockLifetime = 5,
        private readonly int $lockWaitTimeoutMs = 1000,
        private readonly int $lockRetryDelayUs = 1000
    ) {
        parent::__construct($store, $name, $kind, $namespace);

        if ($this->lockLifetime <= 0) {
            throw new \RuntimeException('Array region lockLifetime must be > 0.');
        }
        if ($this->lockWaitTimeoutMs < 0) {
            throw new \RuntimeException('Array region lockWaitTimeoutMs must be >= 0.');
        }
        if ($this->lockRetryDelayUs <= 0) {
            throw new \RuntimeException('Array region lockRetryDelayUs must be > 0.');
        }
    }

    #[\Override]
    public function lock(string $key): Lock
    {
        $lockValue = bin2hex(random_bytes(16));
        $deadline = microtime(true) + ($this->lockWaitTimeoutMs / 1000);

        while (true) {
            $current = $this->locks[$key] ?? null;
            if (is_array($current) && $current['expiresAt'] <= microtime(true)) {
                unset($this->locks[$key]);
                $current = null;
            }

            if (!is_array($current)) {
                $this->locks[$key] = [
                    'expiresAt' => microtime(true) + $this->lockLifetime,
                    'value' => $lockValue,
                ];
                return new Lock($lockValue, $this->lockLifetime);
            }

            if (microtime(true) >= $deadline) {
                throw new \RuntimeException("Failed to acquire cache lock for region '{$this->name}'.");
            }

            usleep($this->lockRetryDelayUs);
        }
    }

    #[\Override]
    public function unlock(string $key, Lock $lock): void
    {
        if (($this->locks[$key]['value'] ?? null) === $lock->getValue()) {
            unset($this->locks[$key]);
        }
    }
}
