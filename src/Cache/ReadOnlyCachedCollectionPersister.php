<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ReadOnlyCachedCollectionPersister extends AbstractCachedCollectionPersister
{
    #[\Override]
    public function store(string $key, array $entry, int $lifetime): void
    {
        $existing = $this->region->get($key);
        if ($existing !== null && $existing !== $entry) {
            throw new \RuntimeException("READ_ONLY collection cache entry '{$key}' cannot be replaced.");
        }
        if ($existing !== null) {
            return;
        }

        parent::store($key, $entry, $lifetime);
    }
}
