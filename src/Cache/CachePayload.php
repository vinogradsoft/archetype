<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal Cache only scalar data in the known binding, row and collection ID shapes. */
final class CachePayload
{
    /**
     * A resource (even a closed one) serializes as zero. An object's serialized
     * properties do not necessarily represent the value passed to the driver.
     *
     * @param array<array-key, mixed> $values
     */
    public static function isCacheable(array $values, int $depth = 2): bool
    {
        foreach ($values as $value) {
            if ($value === null || is_scalar($value)) {
                continue;
            }
            if (!is_array($value) || $depth === 0 || !self::isCacheable($value, $depth - 1)) {
                return false;
            }
        }
        return true;
    }
}
