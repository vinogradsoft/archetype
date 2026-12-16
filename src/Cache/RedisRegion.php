<?php
declare(strict_types=1);

namespace Archetype\Cache;

class RedisRegion implements Region
{
    protected readonly RegionKeySpace $keySpace;

    public function __construct(
        protected readonly \Redis $redis,
        protected readonly string $name,
        string $kind,
        string $namespace = 'archetype:l2'
    ) {
        $this->keySpace = new RegionKeySpace($kind, $name, $namespace);
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function get(string $key): mixed
    {
        $version = $this->currentVersion();
        return $this->decode($this->redis->get($this->keySpace->entryKey($version, $key)));
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $version = $this->currentVersion();
        $entryKey = $this->keySpace->entryKey($version, $key);
        $payload = $this->encode($value);

        $stored = $lifetime > 0
            ? $this->redis->setEx($entryKey, $lifetime, $payload)
            : $this->redis->set($entryKey, $payload);
        if (!$stored) {
            throw new \RuntimeException("Failed to store Redis entry in '{$this->name}'.");
        }
    }

    #[\Override]
    public function evict(string $key): void
    {
        $version = $this->currentVersion();
        $this->redis->del($this->keySpace->entryKey($version, $key));
    }

    #[\Override]
    public function evictAll(): void
    {
        if (!$this->redis->set($this->keySpace->versionKey(), RegionKeySpace::newVersion())) {
            throw new \RuntimeException("Failed to evict Redis region '{$this->name}'.");
        }
    }

    protected function currentVersion(): string
    {
        $versionKey = $this->keySpace->versionKey();
        $version = $this->redis->get($versionKey);
        if (is_string($version) && $version !== '') {
            return $version;
        }

        $candidate = RegionKeySpace::newVersion();
        if ($this->redis->setnx($versionKey, $candidate)) {
            return $candidate;
        }
        $version = $this->redis->get($versionKey);
        if (!is_string($version) || $version === '') {
            throw new \RuntimeException("Missing Redis region version for '{$this->name}'.");
        }
        return $version;
    }

    protected function encode(mixed $value): string
    {
        return serialize(['v' => $value]);
    }

    protected function decode(mixed $payload): mixed
    {
        if (!is_string($payload) || $payload === '') {
            return null;
        }

        $decoded = @unserialize($payload, ['allowed_classes' => false]);
        if (!is_array($decoded) || !array_key_exists('v', $decoded)) {
            return null;
        }

        return $decoded['v'];
    }
}
