<?php
declare(strict_types=1);

namespace Archetype\Cache;

class MemcachedRegion implements Region
{
    protected readonly RegionKeySpace $keySpace;

    public function __construct(
        protected readonly MemcachedMetaClient $memcached,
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
        return RegionCodec::decode($this->memcached->get($this->keySpace->entryKey($version, $key)));
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $version = $this->currentVersion();
        $this->memcached->set($this->keySpace->entryKey($version, $key), RegionCodec::encode($value), $lifetime);
    }

    #[\Override]
    public function evict(string $key): void
    {
        $version = $this->currentVersion();
        $this->memcached->delete($this->keySpace->entryKey($version, $key));
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->memcached->set($this->keySpace->versionKey(), RegionKeySpace::newVersion());
    }

    protected function currentVersion(): string
    {
        $key = $this->keySpace->versionKey();
        $version = $this->memcached->get($key);
        if ($version === null) {
            $candidate = RegionKeySpace::newVersion();
            if ($this->memcached->set($key, $candidate, onlyIfAbsent: true)) {
                return $candidate;
            }
            $version = $this->memcached->get($key);
        }
        if ($version === null || $version === '') {
            throw new \RuntimeException("Missing Memcached region version for '{$this->name}'.");
        }
        return $version;
    }
}
