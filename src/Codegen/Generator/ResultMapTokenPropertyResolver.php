<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class ResultMapTokenPropertyResolver
{
    /**
     * @param array<string, mixed> $writeMapColumns
     */
    public static function normalize(ResultMapIr $resultMap, array $writeMapColumns, string $property): ?string
    {
        if ($property === '') {
            return null;
        }

        if (self::resultMapSupportsProperty($resultMap, $property)) {
            return $property;
        }

        $mapped = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $property);
        return is_string($mapped) && $mapped !== '' ? $mapped : null;
    }

    /**
     * For root-prefixed object tokens we preserve explicit object-field contract:
     * canonicalize through resultMap/writeMap when possible, otherwise keep the original property.
     *
     * @param array<string, mixed> $writeMapColumns
     */
    public static function normalizeOrOriginal(ResultMapIr $resultMap, array $writeMapColumns, string $property): ?string
    {
        if ($property === '') {
            return null;
        }

        return self::normalize($resultMap, $writeMapColumns, $property) ?? $property;
    }

    private static function resultMapSupportsProperty(ResultMapIr $resultMap, string $property): bool
    {
        if (!str_contains($property, '.')) {
            foreach ($resultMap->getFields() as $field) {
                if ($field instanceof FieldMapIr && $field->getProperty() === $property) {
                    return true;
                }
            }

            return false;
        }

        [$root] = explode('.', $property, 2);
        return $resultMap->findEmbeddable($root) !== null;
    }
}
