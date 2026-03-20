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
        $version = $this->currentVersion();
        $lockKey = $this->keySpace->lockKey($version, $key);
        $lockValue = $version . ':' . bin2hex(random_bytes(16));
        $deadline = microtime(true) + ($this->lockWaitTimeoutMs / 1000);

        while (true) {
            $current = $this->store->locks[$lockKey] ?? null;
            if (is_array($current) && (float)($current['expiresAt'] ?? 0.0) <= microtime(true)) {
                unset($this->store->locks[$lockKey]);
                $current = null;
            }

            if (!is_array($current)) {
                $this->store->locks[$lockKey] = [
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
        $version = $this->lockVersion($lock);
        if ($version === null) {
            return;
        }

        $lockKey = $this->keySpace->lockKey($version, $key);
        $current = $this->store->locks[$lockKey] ?? null;
        if (!is_array($current)) {
            return;
        }
        if (($current['value'] ?? null) !== $lock->getValue()) {
            return;
        }

        unset($this->store->locks[$lockKey]);
    }

    #[\Override]
    public function evictAll(): void
    {
        parent::evictAll();

        foreach (array_keys($this->store->locks) as $lockKey) {
            if (str_starts_with($lockKey, $this->keySpace->lockPrefix())) {
                unset($this->store->locks[$lockKey]);
            }
        }
    }

    private function lockVersion(Lock $lock): ?string
    {
        $value = $lock->getValue();
        $pos = strpos($value, ':');
        if ($pos === false || $pos <= 0) {
            return null;
        }

        return substr($value, 0, $pos);
    }
}
