<?php
declare(strict_types=1);

namespace Archetype\Cache;

class ArrayRegion implements Region
{
    protected readonly RegionKeySpace $keySpace;

    public function __construct(
        protected readonly ArrayCacheStore $store,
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
        $entryKey = $this->keySpace->entryKey($version, $key);
        $entry = $this->store->values[$entryKey] ?? null;
        if (!is_array($entry)) {
            return null;
        }
        if (($entry['expiresAt'] ?? 0.0) > 0.0 && (float)$entry['expiresAt'] <= microtime(true)) {
            unset($this->store->values[$entryKey]);
            return null;
        }

        return $entry['value'] ?? null;
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $version = $this->currentVersion();
        $expiresAt = $lifetime > 0 ? microtime(true) + $lifetime : 0.0;
        $this->store->values[$this->keySpace->entryKey($version, $key)] = [
            'expiresAt' => $expiresAt,
            'value' => $value,
        ];
    }

    #[\Override]
    public function evict(string $key): void
    {
        $version = $this->currentVersion();
        unset($this->store->values[$this->keySpace->entryKey($version, $key)]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $nextVersion = (string)(((int)$this->currentVersion()) + 1);
        $this->store->versions[$this->keySpace->versionKey()] = $nextVersion;

        foreach (array_keys($this->store->values) as $entryKey) {
            if (str_starts_with($entryKey, $this->keySpace->entryPrefix())) {
                unset($this->store->values[$entryKey]);
            }
        }
    }

    protected function currentVersion(): string
    {
        $versionKey = $this->keySpace->versionKey();
        $version = $this->store->versions[$versionKey] ?? null;
        if (!is_string($version) || $version === '') {
            $version = '1';
            $this->store->versions[$versionKey] = $version;
        }

        return $version;
    }
}
