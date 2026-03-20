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
        $this->memcached->set(
            $this->keySpace->entryKey($version, $key),
            $this->encode($value),
            $lifetime > 0 ? $lifetime : 0
        );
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
        $versionKey = $this->keySpace->versionKey();
        $current = $this->memcached->get($versionKey);
        $code = $this->memcached->getResultCode();
        if ($code === \Memcached::RES_SUCCESS && (is_int($current) || (is_string($current) && $current !== ''))) {
            if ($this->memcached->increment($versionKey, 1) !== false) {
                return;
            }
        }

        if ($this->memcached->add($versionKey, 2, 0)) {
            return;
        }

        if ($this->memcached->increment($versionKey, 1) === false) {
            $this->memcached->set($versionKey, 2, 0);
        }
    }

    protected function currentVersion(): string
    {
        $versionKey = $this->keySpace->versionKey();
        $version = $this->memcached->get($versionKey);
        $code = $this->memcached->getResultCode();
        if ($code === \Memcached::RES_SUCCESS && (is_int($version) || (is_string($version) && $version !== ''))) {
            return (string)$version;
        }

        $this->memcached->add($versionKey, 1, 0);
        $version = $this->memcached->get($versionKey);
        $code = $this->memcached->getResultCode();
        if ($code === \Memcached::RES_SUCCESS && (is_int($version) || (is_string($version) && $version !== ''))) {
            return (string)$version;
        }

        $this->memcached->set($versionKey, 1, 0);
        return '1';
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
