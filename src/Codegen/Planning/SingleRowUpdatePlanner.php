<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Mapper\MappedProperty;
use Archetype\Sql\SqlBoundUpdate;

/** @internal Unknown SQL remains a valid direct write, with the normal lookup invalidation. */
final readonly class SingleRowUpdatePlanner
{
    /** @var array<string, int> Number of maps referring to each update. */
    private array $owners;
    /** @var array<string, list<string>> Tracked SELECTs by result map, independent of lookup. */
    private array $reads;

    /**
     * @param array<string, ParameterBindingPlan> $bindings
     * @param array<string, SqlPlan> $queries
     */
    public function __construct(
        private LinkedMapping $linked,
        private array $bindings,
        private array $queries,
    ) {
        $owners = $reads = [];
        foreach ($linked->mapper->getResultMaps() as $map) {
            foreach ($map->getUpdateIds() as $id) {
                $owners[$id] = ($owners[$id] ?? 0) + 1;
            }
        }
        foreach ($linked->features->trackedSelects as $id => $_) {
            $reads[$linked->statements[$id]->statement->resultMapId][] = $id;
        }
        $this->owners = $owners;
        $this->reads = $reads;
    }

    public function plan(ResultMapIr $map, UpdateFieldPlan $fields, GraphWriteStep $step): ?SingleRowUpdatePlan
    {
        $id = $step->statementId;
        $reads = $this->reads[$map->getId()] ?? [];
        if ($this->owners[$id] !== 1 || $reads === [] || $step->viaMapper || $step->checkRowCount
            || $map->hasDiscriminator() || isset($this->linked->graph->dmlHelpers[$id])) {
            return null;
        }
        $statement = $this->linked->statements[$id]->statement;
        $entity = array_search(GraphArgument::ENTITY, $step->arguments, true);
        if ($entity === false || count($step->arguments) !== ($step->mask === null ? 1 : 2)
            || $statement->signature->parameters[$entity]->allowsNull || $statement->signature->variadic
            || $statement->signature->references !== [] || $statement->write->bulkParam !== null
            || $statement->tenantColumn !== null || $statement->update->auditAssignments !== []) {
            return null;
        }
        $query = $this->queries[$id];
        $update = self::sql($query, $step);
        if ($update === null) {
            return null;
        }
        foreach ($reads as $read) {
            $select = $this->queries[$read];
            if ($this->linked->statements[$read]->statement->client !== $statement->client
                || $select->alternatives !== [] || !$select->primary->isLiteral()
                || !$update->matchesRead($select->primary->sql)) {
                return null;
            }
        }
        return self::matchBindings(
            $this->linked->mapper, $map, $fields, $entity, $update, $query, $this->bindings[$id],
        );
    }

    private static function sql(SqlPlan $plan, GraphWriteStep $step): ?SqlBoundUpdate
    {
        $variant = $plan->primary;
        if ($plan->alternatives !== [] || $plan->useClientSyntax) {
            return null;
        }
        if ($step->mask === null) {
            return $variant->isLiteral() ? SqlBoundUpdate::parse($variant->sql) : null;
        }
        // Check every independent SET part once, without enumerating the possible masks.
        $folded = $variant->fields?->update;
        if ($folded === null || $variant->deferred !== null || $variant->filters !== [] || $variant->bindings !== []) {
            return null;
        }
        $parts = $folded['parts'];
        foreach ($parts as $part) {
            if (count($part['params']) !== 1 || str_contains($part['sql'], ',')) {
                return null;
            }
        }
        $sql = $folded['head']->getSql() . ' SET ' . implode(', ', array_column($parts, 'sql'))
            . ' ' . $folded['tail']->getSql();
        $update = SqlBoundUpdate::parse($sql);
        return $update !== null && count($update->assignments) === count($parts) ? $update : null;
    }

    private static function matchBindings(
        MapperIr $mapper,
        ResultMapIr $map,
        UpdateFieldPlan $snapshot,
        string $entity,
        SqlBoundUpdate $update,
        SqlPlan $query,
        ParameterBindingPlan $bindings,
    ): ?SingleRowUpdatePlan {
        $ids = $map->getIdProperties();
        if (count($ids) !== count($update->predicates)
            || array_intersect_key($update->assignments, $update->predicates) !== []) {
            return null;
        }
        $parts = $query->primary->fields?->update['parts'] ?? null;
        $class = (new PropertyAccessPlanner($map))->class;
        if ($class === null || $class->hasMethod('__get') || $class->hasMethod('__isset')) {
            return null;
        }

        $keys = $fields = [];
        foreach ($update->assignments + $update->predicates as $column => $name) {
            $path = $parts === null ? ($query->primary->bindings[$name] ?? '') : $name;
            $input = $bindings->inputs[$path] ?? null;
            $read = $input?->read;
            if ($read === null || $input->root !== $entity || $input->embedded !== null
                || !in_array($read->kind, [PropertyReadKind::Property, PropertyReadKind::Reflection], true)
                || $read->field?->getConverter() !== null || $read->field?->getCast() !== null) {
                return null;
            }
            $property = $read->property;
            $field = $map->findField($property);
            if ($field === null || strtoupper($field->getColumn()) !== $column || $field->getConverter() !== null
                || PropertyAccessPlanner::readAccess($mapper, $map, $field) === 'getter'
                || MappedProperty::find($class, $property)?->hasHooks() !== false) {
                return null;
            }
            $key = $query->keys[$path];
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                if (!isset($update->predicates[$column])) {
                    return null;
                }
                $keys[$property] = $key;
            } else {
                if (!isset($update->assignments[$column]) || ($snapshot->properties[$property] ?? null) !== $property
                    || ($parts !== null && $parts[count($fields)]['field'] !== $property)) {
                    return null;
                }
                $fields[$property] = $key;
            }
        }
        // Retain the declaration order used by snapshotEntity(), including for reordered composite IDs.
        $ordered = array_replace(array_intersect_key($snapshot->properties, $fields), $fields);
        return new SingleRowUpdatePlan(
            $map, $entity, array_map(static fn(string $id) => $keys[$id], $ids), $ordered, $parts !== null,
        );
    }
}
