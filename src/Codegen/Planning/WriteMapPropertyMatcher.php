<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

final class WriteMapPropertyMatcher
{
    /**
     * @param array<string, string> $writeMapColumns
     */
    public static function propertyForToken(array $writeMapColumns, string $token): ?string
    {
        if (isset($writeMapColumns[$token])) {
            return $writeMapColumns[$token];
        }
        if (in_array($token, $writeMapColumns, true)) {
            return $token;
        }

        $match = null;
        foreach ($writeMapColumns as $property) {
            if (self::propertyTail($property) === $token) {
                if ($match !== null && $match !== $property) {
                    return null;
                }
                $match = $property;
            }
        }
        return $match;
    }

    /**
     * @param array<string, string> $writeMapColumns
     * @return string[]
     */
    public static function columnsForProperty(array $writeMapColumns, string $property): array
    {
        return array_keys($writeMapColumns, $property, true);
    }

    private static function propertyTail(string $property): string
    {
        $dot = strrpos($property, '.');
        return $dot === false ? $property : substr($property, $dot + 1);
    }
}
