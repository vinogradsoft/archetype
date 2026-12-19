<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Analysis\StatementAnalyzer;
use Archetype\Codegen\Generator\Planner\ParameterBinding;
use Archetype\Codegen\Generator\Planner\ParameterBindingPlan;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Resolve SQL facts through the read and write aliases of one relation. */
final readonly class CollectionKeyResolver
{
    /** @param array<string, ParameterBindingPlan> $bindings */
    public function __construct(private array $bindings, private StatementAnalyzer $analyzer = new StatementAnalyzer()) {}

    /**
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     */
    public function mutates(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $map,
        array $paramColumns,
        ?array $properties = null,
    ): bool {
        $write = $this->writeColumns($mapper, $statement, $map);
        $columns = [];
        foreach ($paramColumns as $name => $column) {
            array_push($columns, ...$this->candidates($column, $properties[$name] ?? null, $write));
        }
        // Unknown assignments cannot justify skipping an old-key check.
        return $this->analyzer->analyze($statement)->writesAny($columns) !== false;
    }

    /**
     * @param list<StatementIr> $statements
     * @param string[] $order
     * @param array<string, string> $columns
     * @param array<string, string>|null $properties
     * @return array<string, list<string>>|null [] for a stable key, null for an unguarded change.
     */
    public function updateKeyFields(
        MapperIr $mapper,
        ResultMapIr $map,
        array $statements,
        array $order,
        array $columns,
        ?array $properties,
    ): ?array {
        $fields = [];
        foreach ($statements as $statement) {
            if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                continue;
            }
            if (!$this->mutates($mapper, $statement, $map, $columns, $properties)) {
                continue;
            }
            $masked = $this->analyzer->analyze($statement)->fieldColumns;
            if ($masked === null || !in_array('fields', $statement->getParamOrder(), true) || $order === []) {
                return null;
            }
            $write = $this->writeColumns($mapper, $statement, $map);
            foreach ($order as $name) {
                $column = $columns[$name] ?? '';
                if ($column === '') {
                    return null;
                }
                $property = $properties[$name] ?? $write[$column] ?? null;
                $aliases = [$name, $column, $write[$column] ?? '', $property ?? ''];
                $targets = $this->candidates($column, $property, $write);
                foreach ($masked as $field => $assigned) {
                    foreach ($targets as $target) {
                        if (isset($assigned[strtoupper($target)])) {
                            // A condition on an unrelated field cannot guard this move.
                            if (!in_array($field, $aliases, true) && !in_array($field, $targets, true)) {
                                return null;
                            }
                            $aliases[] = $field;
                        }
                    }
                }
                $fields[$name] = array_values(array_unique(array_diff([...($fields[$name] ?? []), ...$aliases], [''])));
            }
        }
        return $fields;
    }

    /** Only one distinct prior value can prove a key, even when SQL uses several aliases for it. */
    public function previousInput(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $map,
        string $column,
        ?string $property,
        bool $composite,
    ): ?ParameterBinding {
        $analysis = $this->analyzer->analyze($statement);
        if ($analysis->predicates === []) {
            return null;
        }
        $write = $this->writeColumns($mapper, $statement, $map);
        // The SET target takes precedence over read aliases and placeholder names.
        $columns = array_unique(array_map('strtoupper', $this->candidates($column, $property, $write)));
        $assigned = array_filter($columns, static fn(string $name): bool => isset($analysis->assignments[$name]));
        if (count($assigned) > 1) {
            return null;
        }
        if ($assigned !== []) {
            $columns = $assigned;
        }
        $previous = null;
        foreach ($columns as $candidate) {
            foreach ($analysis->predicates[$candidate] ?? [] as $token) {
                $input = $this->bindings[$statement->getId()]->inputs[$token] ?? null;
                if ($input === null || $input->source !== InputSource::Argument) {
                    return null;
                }
                if ($property !== null && ($token === $property || $input->property() === $property)) {
                    // The new key is evicted too. This covers an OR on a single column,
                    // but not a mix of old and new components in a composite key.
                    if ($composite) {
                        return null;
                    }
                    continue;
                }
                // Alternatives may spell the same object property through different write aliases.
                if ($previous !== null
                    && ($previous->root !== $input->root || $previous->property() !== $input->property())) {
                    return null;
                }
                $previous = $input;
            }
        }
        return $previous;
    }

    /** @return array<string, string> */
    private function writeColumns(MapperIr $mapper, StatementIr $statement, ResultMapIr $map): array
    {
        $id = $statement->getWriteMapId();
        $write = $id !== null ? $mapper->getWriteMap($id) : null;
        return $write !== null && ltrim($write->getType(), '\\') === ltrim($map->getType(), '\\')
            ? WriteMapColumnPlanner::properties($mapper, $write) : [];
    }

    /**
     * @param array<string, string> $write
     * @return list<string>
     */
    private function candidates(string $column, ?string $property, array $write): array
    {
        $names = $property !== null ? WriteMapPropertyMatcher::columnsForProperty($write, $property) : [];
        foreach ([$column, $property] as $name) {
            if ($name === null || $name === '') {
                continue;
            }
            $dot = strrpos($name, '.');
            $names[] = $dot === false ? $name : substr($name, $dot + 1);
        }
        return array_values(array_unique($names));
    }
}
