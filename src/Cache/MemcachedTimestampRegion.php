<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class MemcachedTimestampRegion extends MemcachedRegion implements TimestampRegion
{
    #[\Override]
    public function update(string $key): void
    {
        $this->put($key, time(), 0);
    }

    #[\Override]
    public function getTimestamp(string $key): ?int
    {
        $value = $this->get($key);
        return is_int($value) ? $value : null;
    }
}
