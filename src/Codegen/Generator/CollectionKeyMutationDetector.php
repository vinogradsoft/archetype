<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Analysis\StatementAnalyzer;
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
        $assigned = StatementAnalyzer::assignedColumns($statement->getSql());
        if ($assigned === null) {
            return true;
        }

        $candidates = self::sqlIdentifierCandidates($paramColumns, $properties, $writeMapColumns);
        if ($candidates === []) {
            return true;
        }

        foreach ($candidates as $candidate) {
            if (isset($assigned[strtoupper($candidate)])) {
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
            if ($column !== '') {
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
