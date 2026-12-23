<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** @internal Encodes ID components in the order supplied by the mapper. */
final class IdentityKey
{
    public static function encode(mixed $id): ?string
    {
        return is_array($id) ? self::parts($id, false) : self::component($id);
    }

    /** A single domain value cannot be mistaken for a composite ID. */
    public static function component(mixed $value): ?string
    {
        return self::column($value instanceof \Stringable ? (string)$value : $value);
    }

    /** Database IDs are strict. A malformed cached ID is a miss, just like an incomplete key. */
    public static function column(mixed $value, bool $strict = true): ?string
    {
        if (is_int($value)) {
            return $value === 0 ? null : (string)$value;
        }
        if (is_string($value)) {
            return $value === '' ? null : $value;
        }
        if ($value === null || !$strict) {
            return null;
        }
        throw new \UnexpectedValueException('Expected an integer or string identity component, got ' . get_debug_type($value));
    }

    /** @param list<mixed> $columns */
    public static function columns(array $columns): ?string
    {
        return self::parts($columns, true);
    }

    /** @param array<array-key, mixed> $parts */
    private static function parts(array $parts, bool $raw): ?string
    {
        if ($parts === []) {
            return null;
        }
        if (count($parts) === 1) {
            return $raw ? self::column(reset($parts)) : self::component(reset($parts));
        }
        $key = '';
        foreach ($parts as $value) {
            $part = $raw ? self::column($value) : self::component($value);
            if ($part === null) {
                return null;
            }
            // Byte lengths preserve boundaries even for arbitrary binary strings.
            $key .= strlen($part) . ':' . $part;
        }
        return $key;
    }
}
