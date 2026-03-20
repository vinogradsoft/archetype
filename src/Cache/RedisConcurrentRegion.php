<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class RedisConcurrentRegion extends RedisRegion implements ConcurrentRegion
{
    public function __construct(
        \Redis $redis,
        string $name,
        string $kind,
        string $namespace = 'archetype:l2',
        private readonly int $lockLifetime = 5,
        private readonly int $lockWaitTimeoutMs = 1000,
        private readonly int $lockRetryDelayUs = 1000
    ) {
        parent::__construct($redis, $name, $kind, $namespace);

        if ($this->lockLifetime <= 0) {
            throw new \RuntimeException('Redis region lockLifetime must be > 0.');
        }
        if ($this->lockWaitTimeoutMs < 0) {
            throw new \RuntimeException('Redis region lockWaitTimeoutMs must be >= 0.');
        }
        if ($this->lockRetryDelayUs <= 0) {
            throw new \RuntimeException('Redis region lockRetryDelayUs must be > 0.');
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
            $acquired = $this->redis->set($lockKey, $lockValue, ['nx', 'ex' => $this->lockLifetime]);
            if ($acquired === true || $acquired === 'OK') {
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
        $script = <<<'LUA'
if redis.call('get', KEYS[1]) == ARGV[1] then
    return redis.call('del', KEYS[1])
end
return 0
LUA;

        $this->redis->eval($script, [$lockKey, $lock->getValue()], 1);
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
