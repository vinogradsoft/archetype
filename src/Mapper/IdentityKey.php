<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** @internal Encodes ID components in the order supplied by the mapper. */
final class IdentityKey
{
    public static function encode(mixed $id): ?string
    {
        if (is_array($id) && count($id) === 1) {
            $id = reset($id);
        }
        if (!is_array($id)) {
            return $id === null || $id === '' || $id === 0 ? null : (string)$id;
        }
        if ($id === []) {
            return null;
        }

        $key = '';
        foreach ($id as $value) {
            if ($value === null || $value === '' || $value === 0) {
                return null;
            }
            $part = (string)$value;
            // Byte lengths preserve boundaries even for arbitrary binary strings.
            $key .= strlen($part) . ':' . $part;
        }
        return $key;
    }
}
