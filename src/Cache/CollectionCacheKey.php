<?php
declare(strict_types=1);

namespace Archetype\Cache;

use Archetype\Database\PdoBinding;

/** @internal The mapper supplies the arguments in the single-owner select's parameter order. */
final class CollectionCacheKey
{
    /** A complete write key whose stored representation cannot be inferred. Never a region entry. */
    public const string EVICT_REGION = '*';

    /** @param 'int'|'string'|'bool'|'float' $type */
    public static function argument(mixed $value, string $type): int|string|bool|float|null
    {
        return match ($type) {
            'int' => is_int($value) || (is_string($value) && (string)(int)$value === $value) ? (int)$value : null,
            'string' => is_scalar($value) ? (string)$value : null,
            'float' => is_float($value) || is_int($value) ? (float)$value : null,
            'bool' => match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => null,
            },
        };
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, 'int'|'string'|'bool'|'float'> $types Conversions made by the loader.
     */
    public static function encode(string $relationId, array $params, array $types = []): ?string
    {
        foreach ($types as $name => $type) {
            $value = $params[$name] ?? null;
            $normalized = self::argument($value, $type);
            if ($normalized === null) {
                return null;
            }
            if ($normalized !== $value) {
                $params[$name] = $normalized;
            }
        }

        foreach ($params as $part) {
            if (is_array($part)) {
                try {
                    PdoBinding::type($part);
                } catch (\InvalidArgumentException) {
                    // Bypass the cache. The actual client owns binding errors.
                    return null;
                }
            }
        }
        $floats = '';
        if (!CachePayload::isCacheable($params, floatBytes: $floats)) {
            return null;
        }
        // Keep the double type tags in place but never serialize their rounded values.
        // A worker with a different serialize_precision must be able to evict the same entry.
        if ($floats !== '') {
            $params = self::floatPlaceholders($params);
        }
        return 'c3:' . hash('xxh128', serialize([$relationId, $params, $floats]));
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function floatPlaceholders(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $result[$key] = is_array($value) ? self::floatPlaceholders($value) : (is_float($value) ? 0.0 : $value);
        }
        return $result;
    }
}
