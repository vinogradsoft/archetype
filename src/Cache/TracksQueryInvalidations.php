<?php
declare(strict_types=1);

namespace Archetype\Cache;

/**
 * @internal An opaque logical stamp. Equality does not depend on clock skew
 * between writers, timestamp precision or restoration of an evicted counter.
 */
trait TracksQueryInvalidations
{
    #[\Override]
    public function update(string $key): void
    {
        $this->put($key, random_int(1, PHP_INT_MAX), 0);
    }

    #[\Override]
    public function getTimestamp(string $key): ?int
    {
        $value = $this->get($key);
        return is_int($value) ? $value : null;
    }
}
