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
     * @param string|null $floatBytes Collect exact doubles in traversal order for query keys.
     */
    public static function isCacheable(array $values, int $depth = 2, ?string &$floatBytes = null): bool
    {
        foreach ($values as $value) {
            if (is_scalar($value)) {
                if ($floatBytes !== null && is_float($value)) {
                    $floatBytes .= pack('E', $value);
                }
                continue;
            }
            if ($value === null) {
                continue;
            }
            if (!is_array($value) || $depth === 0 || !self::isCacheable($value, $depth - 1, $floatBytes)) {
                return false;
            }
        }
        return true;
    }
}
