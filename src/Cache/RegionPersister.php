<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal Entity and collection entries use the same region policies. */
final readonly class RegionPersister
{
    private bool $readOnly;
    private ?ConcurrentRegion $locks;
    private ?CacheEvents $events;

    public function __construct(private Region $region, string $usage, ?L2CacheLogger $logger = null)
    {
        $this->readOnly = $usage === 'read_only';
        $this->locks = match ($usage) {
            'read_only', 'nonstrict_read_write' => null,
            'read_write' => $region instanceof ConcurrentRegion
                ? $region
                : throw new \RuntimeException("Cache region '{$region->getName()}' must implement ConcurrentRegion for read_write usage."),
            default => throw new \RuntimeException("Unsupported cache usage '{$usage}'."),
        };
        $this->events = $logger === null ? null : new CacheEvents($logger);
    }

    public function getRegionName(): string
    {
        return $this->region->getName();
    }

    /** @return array<array-key, mixed>|null */
    public function load(string $key): ?array
    {
        $entry = $this->region->get($key);
        $this->events?->read($this->getRegionName(), $key, is_array($entry));
        return is_array($entry) ? $entry : null;
    }

    /** @param array<array-key, mixed> $entry */
    public function store(string $key, array $entry, int $lifetime): void
    {
        if ($lifetime < 0) {
            throw new \RuntimeException('Cache lifetime must be >= 0.');
        }
        if (!CachePayload::isCacheable($entry)) {
            $this->evict($key);
            return;
        }
        if ($this->readOnly) {
            $existing = $this->region->get($key);
            if ($existing !== null) {
                if ($existing !== $entry) {
                    throw new \RuntimeException("READ_ONLY cache entry '{$key}' cannot be replaced.");
                }
                return;
            }
        }

        $lock = $this->locks?->lock($key);
        try {
            $this->region->put($key, $entry, $lifetime);
        } finally {
            if ($lock !== null) {
                $this->locks->unlock($key, $lock);
            }
        }
        $this->events?->put($this->getRegionName(), $key);
    }

    public function evict(string $key): void
    {
        $lock = $this->locks?->lock($key);
        try {
            $this->region->evict($key);
        } finally {
            if ($lock !== null) {
                $this->locks->unlock($key, $lock);
            }
        }
        $this->events?->evict($this->getRegionName(), $key);
    }

    public function evictRegion(): void
    {
        $this->region->evictAll();
        $this->events?->evict($this->getRegionName());
    }
}
