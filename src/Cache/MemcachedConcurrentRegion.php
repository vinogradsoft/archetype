<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class MemcachedConcurrentRegion extends MemcachedRegion implements ConcurrentRegion
{
    public function __construct(
        MemcachedMetaClient $memcached,
        string $name,
        string $kind,
        string $namespace = 'archetype:l2',
        private readonly int $lockLifetime = 5,
        private readonly int $lockWaitTimeoutMs = 1000,
        private readonly int $lockRetryDelayUs = 1000
    ) {
        parent::__construct($memcached, $name, $kind, $namespace);

        if ($this->lockLifetime <= 0) {
            throw new \RuntimeException('Memcached region lockLifetime must be > 0.');
        }
        if ($this->lockWaitTimeoutMs < 0) {
            throw new \RuntimeException('Memcached region lockWaitTimeoutMs must be >= 0.');
        }
        if ($this->lockRetryDelayUs <= 0) {
            throw new \RuntimeException('Memcached region lockRetryDelayUs must be > 0.');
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
            if ($this->memcached->set($lockKey, $lockValue, $this->lockLifetime, onlyIfAbsent: true)) {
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
        $version = $lock->regionVersion();
        if ($version === null) {
            return;
        }

        $lockKey = $this->keySpace->lockKey($version, $key);
        $this->memcached->delete($lockKey, $lock->getValue());
    }
}
