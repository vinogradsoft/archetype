<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ReadWriteCachedCollectionPersister extends AbstractCachedCollectionPersister
{
    public function __construct(
        private readonly ConcurrentRegion $concurrentRegion,
        ?L2CacheLogger $logger = null
    ) {
        parent::__construct($concurrentRegion, $logger);
    }

    #[\Override]
    public function store(string $key, array $entry, int $lifetime): void
    {
        $lock = $this->concurrentRegion->lock($key);
        try {
            parent::store($key, $entry, $lifetime);
        } finally {
            $this->concurrentRegion->unlock($key, $lock);
        }
    }

    #[\Override]
    public function evict(string $key): void
    {
        $lock = $this->concurrentRegion->lock($key);
        try {
            parent::evict($key);
        } finally {
            $this->concurrentRegion->unlock($key, $lock);
        }
    }
}
