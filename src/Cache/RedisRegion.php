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
        self::requireRawValues($redis);
        $this->keySpace = new RegionKeySpace($kind, $name, $namespace);
    }

    /** @internal The application owns the client and can change its options after construction. */
    public static function requireRawValues(\Redis $redis): void
    {
        if ($redis->getOption(\Redis::OPT_SERIALIZER) !== \Redis::SERIALIZER_NONE) {
            throw new \InvalidArgumentException('Redis L2 caching requires Redis::SERIALIZER_NONE.');
        }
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
        return RegionCodec::decode($this->redis->get($this->keySpace->entryKey($version, $key)));
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $version = $this->currentVersion();
        $entryKey = $this->keySpace->entryKey($version, $key);
        $payload = RegionCodec::encode($value);

        $stored = $lifetime > 0
            ? $this->redis->setex($entryKey, $lifetime, $payload)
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
        self::requireRawValues($this->redis);
        if (!$this->redis->set($this->keySpace->versionKey(), RegionKeySpace::newVersion())) {
            throw new \RuntimeException("Failed to evict Redis region '{$this->name}'.");
        }
    }

    protected function currentVersion(): string
    {
        self::requireRawValues($this->redis);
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
}
