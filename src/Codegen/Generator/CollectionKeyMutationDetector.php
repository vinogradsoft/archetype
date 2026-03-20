<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\StatementIr;

final class CollectionKeyMutationDetector
{
    /**
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     * @param array<string, mixed> $writeMapColumns
     */
    public static function statementMutates(
        StatementIr $statement,
        array $paramColumns,
        ?array $properties = null,
        array $writeMapColumns = []
    ): bool {
        $setClause = StatementPatternSql::extractSetClause($statement);
        if ($setClause === null) {
            return true;
        }

        $candidates = self::sqlIdentifierCandidates($paramColumns, $properties, $writeMapColumns);
        if ($candidates === []) {
            return true;
        }

        foreach ($candidates as $candidate) {
            $pattern = '/\b' . preg_quote($candidate, '/') . '\b\s*=/i';
            if (preg_match($pattern, $setClause) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     * @param array<string, mixed> $writeMapColumns
     * @return string[]
     */
    public static function sqlIdentifierCandidates(
        array $paramColumns,
        ?array $properties = null,
        array $writeMapColumns = []
    ): array {
        $candidates = [];

        foreach ($paramColumns as $paramName => $column) {
            if (is_string($column) && $column !== '') {
                $candidates[$column] = true;
            }

            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            if (!is_string($property) || $property === '') {
                continue;
            }

            foreach (WriteMapPropertyMatcher::columnsForProperty($writeMapColumns, $property) as $candidate) {
                if ($candidate !== '') {
                    $candidates[$candidate] = true;
                }
            }
        }

        return array_keys($candidates);
    }
}
