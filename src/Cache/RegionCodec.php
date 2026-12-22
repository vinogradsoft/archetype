<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal The shared Redis and Memcached value format. CachePayload checks rows before storage. */
final class RegionCodec
{
    public static function encode(mixed $value): string
    {
        return serialize(['v' => $value]);
    }

    public static function decode(mixed $payload): mixed
    {
        if (!is_string($payload) || $payload === '') {
            return null;
        }
        $decoded = @unserialize($payload, ['allowed_classes' => false]);
        return is_array($decoded) ? ($decoded['v'] ?? null) : null;
    }
}
