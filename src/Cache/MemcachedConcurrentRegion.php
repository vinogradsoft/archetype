<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class MemcachedConcurrentRegion extends MemcachedRegion implements ConcurrentRegion
{
    public function __construct(
        \Memcached $memcached,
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
            if ($this->memcached->add($lockKey, $lockValue, $this->expiration($this->lockLifetime))) {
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
        $current = $this->memcached->get($lockKey, null, \Memcached::GET_EXTENDED);
        if (!is_array($current) || $this->memcached->getResultCode() !== \Memcached::RES_SUCCESS) {
            return;
        }
        $value = $current['value'] ?? null;
        $cas = $current['cas'] ?? null;
        if (!is_string($value) || $value !== $lock->getValue()) {
            return;
        }
        if (!is_string($cas) && !is_int($cas) && !is_float($cas)) {
            return;
        }

        if ($this->memcached->cas($cas, $lockKey, '__released__', 1)) {
            $this->memcached->delete($lockKey);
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
