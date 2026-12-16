<?php
declare(strict_types=1);

namespace Archetype\Cache;

class MemcachedRegion implements Region
{
    protected readonly RegionKeySpace $keySpace;

    public function __construct(
        protected readonly \Memcached $memcached,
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
        return $this->decode($this->memcached->get($this->keySpace->entryKey($version, $key)));
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $version = $this->currentVersion();
        if (!$this->memcached->set(
            $this->keySpace->entryKey($version, $key),
            $this->encode($value),
            $this->expiration($lifetime),
        )) {
            throw new \RuntimeException("Failed to store Memcached entry in '{$this->name}'.");
        }
    }

    protected function expiration(int $lifetime): int
    {
        // Above 30 days Memcached expects an absolute Unix timestamp.
        return $lifetime > 30 * 86400 ? time() + $lifetime : max(0, $lifetime);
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
        if (!$this->memcached->set($this->keySpace->versionKey(), RegionKeySpace::newVersion())) {
            throw new \RuntimeException("Failed to evict Memcached region '{$this->name}'.");
        }
    }

    protected function currentVersion(): string
    {
        $key = $this->keySpace->versionKey();
        $version = $this->memcached->get($key);
        if ($this->memcached->getResultCode() === \Memcached::RES_NOTFOUND) {
            $candidate = RegionKeySpace::newVersion();
            if ($this->memcached->add($key, $candidate)) {
                return $candidate;
            }
            $version = $this->memcached->get($key);
        }
        if (!is_string($version) || $version === '') {
            throw new \RuntimeException("Missing Memcached region version for '{$this->name}'.");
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
