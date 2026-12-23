<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Analysis\StatementAnalyzer;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;

/**
 * @internal Resolve SQL facts through the read and write aliases of one relation.
 * @phpstan-import-type Source from StatementKeyPlan
 */
final readonly class CollectionKeyResolver
{
    private StatementAnalyzer $analyzer;

    /** @param array<string, ParameterBindingPlan> $bindings */
    public function __construct(
        private LinkedMapping $linked,
        private array $bindings,
    ) {
        $this->analyzer = new StatementAnalyzer($linked->dialect?->lexerMode() ?? 'portable');
    }

    /**
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     */
    public function mutates(
        StatementIr $statement,
        ResultMapIr $map,
        array $paramColumns,
        ?array $properties = null,
    ): bool {
        $columns = [];
        foreach ($paramColumns as $name => $column) {
            array_push($columns, ...$this->candidates($statement, $map, $column, $properties[$name] ?? null));
        }
        // Unknown assignments cannot justify skipping an old-key check.
        return $this->analyzer->analyze($statement)->writesAny($columns) !== false;
    }

    /**
     * @param list<StatementIr> $statements
     * @param string[] $order
     * @param array<string, string> $columns
     * @param array<string, string>|null $properties
     * @return array<string, list<string>> Written components and their actual SET guards.
     *         An empty list means the component can change without a field mask.
     */
    public function keyWrites(
        ResultMapIr $map,
        array $statements,
        array $order,
        array $columns,
        ?array $properties,
        string $relationId,
    ): array {
        $writes = [];
        $uncertain = null;
        foreach ($statements as $statement) {
            if ($statement->kind !== StatementIr::KIND_UPDATE) {
                continue;
            }
            $facts = $this->analyzer->analyze($statement);
            $write = $this->linked->writeFor($statement->id, $map)->properties ?? [];
            $masked = in_array('fields', $statement->getParamOrder(), true);
            foreach ($order as $name) {
                $column = $columns[$name];
                $property = $properties[$name] ?? $write[$column] ?? null;
                $targets = $this->candidates($statement, $map, $column, $property);
                foreach ($targets as $target) {
                    $key = strtoupper($target);
                    if ($facts->assignments !== null && !isset($facts->assignments[$key])) {
                        continue;
                    }
                    $guard = $facts->assignmentGuards[$key] ?? null;
                    if ($guard !== null && (!$masked || $guard === false
                        || ($guard !== $name && !in_array($guard, $targets, true)))) {
                        // A condition on another property does not prove which tuple is written.
                        $uncertain = [$statement, $target];
                        $guard = null;
                    }
                    // An unconditional assignment dominates masks of other write steps.
                    if ($guard === null) {
                        $writes[$name] = [];
                    } elseif (($writes[$name] ?? null) !== [] && !in_array($guard, $writes[$name] ?? [], true)) {
                        $writes[$name][] = $guard;
                    }
                }
            }
        }
        if ($uncertain !== null && count($writes) > 1) {
            [$statement, $column] = $uncertain;
            throw StatementPlanException::collectionMutation(
                $statement, $relationId, "conditional composite key column '{$column}'. Use direct fields.* tests in SET",
            );
        }
        return $writes;
    }

    /**
     * A well-formed lookup proves nothing about a different row. Check the actual
     * bound inputs, including write aliases, before generating either write path.
     * @param array<string, string> $columns
     * @param array<string, string> $properties
     */
    public function verifyWrite(
        StatementIr $statement,
        CrudEvictionPlan|BatchEvictionPlan $plan,
        array $columns,
        array $properties,
    ): void {
        $insert = $statement->kind === StatementIr::KIND_INSERT;
        if ($plan instanceof BatchEvictionPlan) {
            $identity = StatementKeyPlan::forEntity(
                array_combine($plan->map->getIdColumns(), $plan->map->getIdProperties()), parameter: $plan->batchParam,
            );
            $current = $plan->current !== null && ($insert || $plan->mutationType === 'update_batch')
                ? StatementKeyPlan::forEntity($plan->current->paramProperties, parameter: $plan->batchParam) : null;
        } else {
            if ($insert) {
                return;
            }
            $identity = $plan->snapshotFields !== null ? $plan->identity : null;
            $identity ??= $plan->lookup !== null ? $plan->recovery : null;
            $current = $plan->current;
        }
        if ($identity !== null) {
            $this->verifyIdentity($statement, $plan->map, $plan->relationId, $identity);
        }
        if ($current === null || $statement->kind === StatementIr::KIND_DELETE) {
            return;
        }

        $assignments = $this->analyzer->analyze($statement)->assignments;
        foreach ($current->paramSources as $source) {
            $name = $source['paramName'];
            $property = $properties[$name] ?? null;
            $found = false;
            foreach ($this->candidates($statement, $plan->map, $columns[$name], $property) as $column) {
                $target = strtoupper($column);
                $found = $found || isset($assignments[$target]);
                if ($assignments === null || (isset($assignments[$target])
                    && !$this->matchesInput($statement, $source, $assignments[$target]))) {
                    $clause = $insert ? 'INSERT' : 'SET';
                    throw StatementPlanException::collectionMutation(
                        $statement, $plan->relationId, "{$clause} column '{$column}' bound directly to the current key '{$name}'",
                    );
                }
            }
            if ($insert && !$found) {
                throw StatementPlanException::collectionMutation($statement, $plan->relationId, "INSERT missing key '{$name}'");
            }
        }
    }

    public function verifyIdentity(
        StatementIr $statement,
        ResultMapIr $map,
        string $relationId,
        StatementKeyPlan $identity,
    ): void {
        $facts = $this->analyzer->analyze($statement);
        $write = $this->linked->writeFor($statement->id, $map);
        $lookup = $this->linked->lookups[$map->getId()] ?? null;
        $ids = $map->getIdProperties();
        foreach ($identity->paramSources as $index => $source) {
            $argument = $identity->lookup?->source->arguments[$index] ?? null;
            $alias = $argument['column'] ?? $source['paramName'];
            $property = $argument['property'] ?? $ids[$index];
            $column = $write->byPath[$property] ?? $lookup->columns[$alias] ?? $alias;
            $assignment = $facts->assignments[strtoupper($column)] ?? null;
            $insert = $statement->kind === StatementIr::KIND_INSERT;
            if ($insert || ($statement->write?->bulkParam !== null && $assignment !== null)) {
                if (!$this->matchesInput($statement, $source, $assignment ?? false)) {
                    $clause = $insert ? 'INSERT' : 'SET';
                    throw StatementPlanException::collectionMutation(
                        $statement, $relationId, "{$clause} column '{$column}' bound directly to the ID '{$property}'",
                    );
                }
            }
            if ($insert) {
                continue;
            }
            $tokens = $facts->predicates[strtoupper($column)] ?? [];
            if ($tokens === [] && $write === null && $lookup === null && $property !== $alias) {
                $tokens = $facts->predicates[strtoupper($property)] ?? [];
            }
            if ($tokens === [] || !array_all($tokens, fn(string $path): bool => $this->matchesInput($statement, $source, $path))) {
                throw StatementPlanException::collectionMutation(
                    $statement, $relationId, "WHERE column '{$column}' bound to the same ID as '{$property}' on every branch",
                );
            }
        }
    }

    /** @param Source $source */
    private function matchesInput(StatementIr $statement, array $source, string|false $path): bool
    {
        $input = $path === false ? null : ($this->bindings[$statement->id]->inputs[$path] ?? null);
        $kind = $source['sourceParam'] === $statement->write?->bulkParam ? InputSource::BulkItem : InputSource::Argument;
        return $input?->source === $kind
            && $input->root === $source['sourceParam'] && $input->property() === $source['property'];
    }

    /**
     * Multiple statements can write different tables for one entity. A lookup on
     * an unrelated table or client cannot identify the affected row.
     * @param list<StatementIr> $statements
     */
    public function matchesWrites(PrimaryKeyLookup $lookup, array $statements): bool
    {
        $matched = $statements === [];
        foreach ($statements as $statement) {
            if ($statement->client !== $lookup->client || $statement->tenantColumn !== null) {
                return false;
            }
            $matched = $matched || $this->analyzer->analyze($statement)->table === $lookup->table;
        }
        return $matched;
    }

    /**
     * A read alias alone cannot override an assignment to a known physical column.
     * Resolve the whole write chain before choosing the output spelling.
     *
     * @param list<StatementIr> $statements
     */
    public function lookupColumn(
        array $statements,
        ResultMapIr $map,
        string $column,
        ?string $property,
        PrimaryKeyLookup $lookup,
    ): ?string {
        $alias = $property === null ? null : ($this->linked->resultColumns[$map->getId()]->byPath[$property] ?? null);
        $physical = [];
        foreach ($statements as $statement) {
            $write = $this->linked->writeFor($statement->id, $map);
            $field = $property === null ? null : ($write->byPath[$property] ?? null);
            if ($field !== null) {
                $physical[$field] = true;
            }
            $analysis = $this->analyzer->analyze($statement);
            foreach ($this->candidates($statement, $map, $column, $property) as $candidate) {
                if (isset($analysis->assignments[strtoupper($candidate)])) {
                    if ($analysis->table !== $lookup->table) {
                        return null;
                    }
                    $physical[$candidate] = true;
                }
            }
        }
        if (count($physical) > 1) {
            return null;
        }
        $source = array_key_first($physical) ?? ($alias === null ? $column : ($lookup->columns[$alias] ?? $alias));
        foreach ($statements as $statement) {
            $mapped = $this->linked->writeFor($statement->id, $map)->properties[$source] ?? null;
            if ($mapped !== null && $property !== null && $mapped !== $property) {
                return null;
            }
        }
        return $lookup->outputFor($source, $alias);
    }

    /** Only one distinct prior value can prove a key, even when SQL uses several aliases for it. */
    public function previousInput(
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
        // The SET target takes precedence over read aliases and placeholder names.
        $columns = array_unique(array_map('strtoupper', $this->candidates($statement, $map, $column, $property)));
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
                $input = $this->bindings[$statement->id]->inputs[$token] ?? null;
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

    /** @return list<string> */
    private function candidates(StatementIr $statement, ResultMapIr $map, string $column, ?string $property): array
    {
        $names = [];
        if ($property !== null) {
            $write = $this->linked->writeFor($statement->id, $map)->properties ?? [];
            $names = WriteMapPropertyMatcher::columnsForProperty($write, $property);
            $alias = $this->linked->resultColumns[$map->getId()]->byPath[$property] ?? null;
            $lookup = $this->linked->lookups[$map->getId()] ?? null;
            if ($alias !== null && isset($lookup->columns[$alias]) && $this->matchesWrites($lookup, [$statement])) {
                $names[] = $lookup->columns[$alias];
            }
        }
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
