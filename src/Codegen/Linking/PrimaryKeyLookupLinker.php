<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Mapper\MappedProperty;
use Archetype\Sql\SqlBoundSelect;

/** @internal Only explicit declarations are candidates. SQL must prove the complete key. */
final readonly class PrimaryKeyLookupLinker
{
    /**
     * @param array<string, MapColumns<ResultMapIr>> $results
     * @param array<string, RelationQuery> $queries
     */
    public function __construct(private array $results, private array $queries) {}

    /**
     * @param array<string, LinkedStatement> $statements
     * @param array<string, Discriminator> $discriminators
     * @return array<string, PrimaryKeyLookup> By result map, for the active profile.
     */
    public function link(MapperIr $mapper, array $statements, array $discriminators): array
    {
        $lookups = [];
        foreach ($statements as $method) {
            $statement = $method->statement;
            if ($statement->select?->lookup === null) {
                continue;
            }
            try {
                $lookup = $this->resolve($mapper, $method, $discriminators[$statement->resultMapId] ?? null, $statements);
                if (isset($lookups[$lookup->mapId])) {
                    $other = $lookups[$lookup->mapId]->statementId;
                    throw new MappingException(
                        "Only one lookup per resultMap '{$lookup->mapId}' is allowed, found '{$other}' and '{$statement->id}'"
                    );
                }
                $lookups[$lookup->mapId] = $lookup;
            } catch (MappingException $error) {
                throw $error->inStatement($statement);
            }
        }
        return $lookups;
    }

    /** @param array<string, LinkedStatement> $statements */
    private function resolve(
        MapperIr $mapper,
        LinkedStatement $method,
        ?Discriminator $discriminator,
        array $statements,
    ): PrimaryKeyLookup {
        $statement = $method->statement;
        $map = $method->resultMap;
        $options = $statement->select;
        $context = "lookup on select '{$statement->id}'";
        $reuse = match ($options->lookup) {
            'primaryKey' => true,
            'cache' => false,
            default => throw new MappingException("Unknown {$context}, expected primaryKey or cache"),
        };
        $signature = $statement->signature;
        if ($map === null || $signature === null
            || $options->readOnly || $options->noIdentity || $options->stream
            || $options->resultType !== null) {
            throw new MappingException("{$context} requires one managed entity and a typed interface");
        }
        if ($statement->isDynamic() || $options->hasRuntimeOptions() || $options->resultCacheTtl !== null
            || $statement->inputs->textParams !== [] || $statement->textSubstitution !== null) {
            throw new MappingException("{$context} requires static SQL without locks, query options or result cache");
        }
        if ($mapper->getTenantColumn() !== null || $mapper->getSoftDeleteColumn() !== null
            || $mapper->getGlobalFilter() !== null || $statement->tenantColumn !== null || $statement->tenantParam !== null
            || $options->softDeleteColumn !== null || $options->globalFilters !== [] || $options->globalFilterParams !== []) {
            throw new MappingException("{$context} cannot use tenant scope, soft delete or filters");
        }
        if ($signature->returnType->className() === null) {
            throw new MappingException("{$context} requires a single entity return type");
        }

        $sql = SqlBoundSelect::parse($statement->sql)
            ?? throw new MappingException("{$context} requires SELECT columns FROM one_table WHERE primary_key");
        foreach ($discriminator?->maps() ?? [$map] as $target) {
            foreach ([...$target->getAssociations(), ...$target->getCollections()] as $relation) {
                if ($reuse || $relation->getSelectId() === null) {
                    throw new MappingException("{$context} cannot load relations except secondary selects with lookup=\"cache\"");
                }
            }
        }
        $required = MapColumns::rowNames($map, $discriminator, $this->results, $this->queries);
        if ($sql->columns !== null) {
            $missing = array_diff($required, array_keys($sql->columns));
            if ($missing !== []) {
                throw new MappingException("{$context} must select all mapped columns, missing " . implode(', ', $missing));
            }
        }

        $bindings = $this->bindings($method, $sql, $statements, $context);
        $arguments = [];
        foreach ($signature->parameters as $name => $type) {
            $property = $bindings[$name];
            $arguments[] = [
                'paramName' => $name, 'property' => $property,
                'column' => $this->results[$map->getId()]->byPath[$property], 'type' => $type->name,
            ];
        }
        return new PrimaryKeyLookup(
            $statement->id, $map->getId(), $statement->client, $statement->profile, $reuse,
            $bindings, $arguments, $sql->table, $sql->columns, $required,
        );
    }

    /**
     * @param array<string, LinkedStatement> $statements
     * @return array<string, string>
     */
    private function bindings(LinkedStatement $method, SqlBoundSelect $sql, array $statements, string $context): array
    {
        $map = $method->resultMap;
        $statement = $method->statement;
        $signature = $statement->signature;
        $params = $sql->predicates;
        $bindings = [];
        $class = class_exists($map->getType()) ? new \ReflectionClass($map->getType()) : null;
        foreach ($map->getIdProperties() as $property) {
            $field = $map->findField($property) ?? throw new \LogicException("Missing ID property '{$property}'");
            $column = $field->getColumn();
            $physical = $sql->columns[$column] ?? $column;
            // A projection alias cannot turn an unrelated predicate into a primary key.
            $written = [];
            foreach ([...$map->getInsertIds(), ...$map->getUpdateIds(), ...$map->getDeleteIds()] as $id) {
                $write = $statements[$id]->writeMap ?? null;
                if ($write?->type === $this->results[$map->getId()]->type && isset($write->byPath[$property])) {
                    $written[$write->byPath[$property]] = true;
                }
            }
            if ($written === [] ? ($physical !== $column && $physical !== $property)
                : count($written) !== 1 || !isset($written[$physical])) {
                throw new MappingException("{$context} cannot verify physical ID column '{$physical}' for '{$property}'");
            }
            $param = $params[$physical] ?? null;
            if ($param === null || isset($bindings[$param]) || $field->getConverter() !== null
                || !in_array($field->getCast(), [null, 'int', 'string'], true)) {
                throw new MappingException("{$context} requires a distinct scalar binding for ID column '{$column}'");
            }
            $type = $signature->parameters[$param] ?? null;
            if ($signature->variadic || $type === null || $type->allowsNull
                || !in_array($type->name, ['int', 'string'], true)) {
                throw new MappingException("{$context} requires scalar int or string key parameters");
            }
            $slot = $class === null ? null : MappedProperty::find($class, $property)?->getType();
            if (($field->getCast() !== null && $field->getCast() !== $type->name)
                || ($slot instanceof \ReflectionNamedType && in_array($slot->getName(), ['int', 'string'], true)
                    && $slot->getName() !== $type->name)) {
                throw new MappingException("{$context} parameter '{$param}' does not match the type of ID '{$property}'");
            }
            $bindings[$param] = $property;
            unset($params[$physical]);
        }
        if ($bindings === [] || $params !== [] || array_diff(array_keys($bindings), $statement->inputs->params) !== []) {
            throw new MappingException("{$context} must bind exactly the full primary key");
        }
        if (count($bindings) !== count($signature->parameters)) {
            throw new MappingException("{$context} requires exactly one parameter per ID column");
        }
        return $bindings;
    }
}
