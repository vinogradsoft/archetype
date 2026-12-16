<?php
declare(strict_types=1);

namespace Archetype\Cache;

class ArrayRegion implements Region
{
    /** @var array<array-key, array{expiresAt:float, value:mixed}> */
    private array $entries;
    /** @var array<array-key, array{expiresAt:float, value:string}> */
    protected array $locks;

    public function __construct(
        ArrayCacheStore $store,
        protected readonly string $name,
        string $kind,
        string $namespace = 'archetype:l2'
    ) {
        $bucket = (new RegionKeySpace($kind, $name, $namespace))->entryPrefix();
        $store->values[$bucket] ??= [];
        $store->locks[$bucket] ??= [];
        $this->entries =& $store->values[$bucket];
        $this->locks =& $store->locks[$bucket];
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function get(string $key): mixed
    {
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        if ($entry['expiresAt'] > 0.0 && $entry['expiresAt'] <= microtime(true)) {
            unset($this->entries[$key]);
            return null;
        }

        return $entry['value'];
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $expiresAt = $lifetime > 0 ? microtime(true) + $lifetime : 0.0;
        $this->entries[$key] = [
            'expiresAt' => $expiresAt,
            'value' => $value,
        ];
    }

    #[\Override]
    public function evict(string $key): void
    {
        unset($this->entries[$key]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->entries = [];
        $this->locks = [];
    }
}
