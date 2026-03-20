<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class WriteMapPropertyMatcher
{
    /**
     * @param array<string, mixed> $writeMapColumns
     */
    public static function propertyForToken(array $writeMapColumns, string $token): ?string
    {
        if (array_key_exists($token, $writeMapColumns)) {
            $property = self::extractProperty($writeMapColumns[$token]);
            if ($property !== null) {
                return $property;
            }
        }

        $exactMatches = [];
        foreach ($writeMapColumns as $entry) {
            $property = self::extractProperty($entry);
            if ($property === $token) {
                $exactMatches[$property] = true;
            }
        }
        if (count($exactMatches) === 1) {
            return array_key_first($exactMatches);
        }

        $tailMatches = [];
        foreach ($writeMapColumns as $entry) {
            $property = self::extractProperty($entry);
            if ($property === null) {
                continue;
            }
            if (self::propertyTail($property) === $token) {
                $tailMatches[$property] = true;
            }
        }
        if (count($tailMatches) === 1) {
            return array_key_first($tailMatches);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $writeMapColumns
     * @return string[]
     */
    public static function columnsForProperty(array $writeMapColumns, string $property): array
    {
        $columns = [];
        foreach ($writeMapColumns as $column => $entry) {
            $entryProperty = self::extractProperty($entry);
            if ($entryProperty !== $property) {
                continue;
            }
            $columns[] = (string) $column;
        }

        return $columns;
    }

    private static function extractProperty(mixed $entry): ?string
    {
        if (is_string($entry) && $entry !== '') {
            return $entry;
        }
        if (is_array($entry)) {
            $property = $entry['property'] ?? null;
            if (is_string($property) && $property !== '') {
                return $property;
            }
        }

        return null;
    }

    private static function propertyTail(string $property): string
    {
        if (!str_contains($property, '.')) {
            return $property;
        }

        $tail = substr($property, strrpos($property, '.') + 1);
        return $tail === false ? $property : $tail;
    }
}
