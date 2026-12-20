<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;

/** Compile an explicit entity lookup. Ordinary SQL is never inspected for cache eligibility. */
final class PrimaryKeyLookupLinker
{
    private const string IDENTIFIER = '[a-zA-Z_][a-zA-Z_0-9]*';

    public function link(
        MapperIr $mapper,
        StatementIr $statement,
        ?ResultMapIr $map,
        ?Discriminator $discriminator,
    ): void {
        $id = $statement->id;
        $options = $statement->select;
        $context = "lookup on select '{$id}'";
        if ($options->lookup !== 'primaryKey') {
            throw new MappingException("Unknown {$context}, expected primaryKey");
        }

        $signature = $statement->signature;
        if ($map === null || $signature === null
            || $options->readOnly || $options->noIdentity || $options->stream
            || $options->resultType !== null) {
            throw new MappingException("{$context} requires one managed entity and a typed interface");
        }
        if ($statement->isDynamic() || $options->lockMode !== null
            || $options->criteriaId !== null || $options->projectionId !== null
            || $options->paginationId !== null || $options->resultCacheTtl !== null
            || $statement->inputs->textParams !== [] || $statement->textSubstitution !== null) {
            throw new MappingException("{$context} requires static SQL without locks, query options or result cache");
        }
        if ($mapper->getTenantColumn() !== null || $mapper->getSoftDeleteColumn() !== null
            || $mapper->getGlobalFilter() !== null || $statement->tenantColumn !== null
            || $options->softDeleteColumn !== null || $options->withDeletedParam !== null
            || $options->policyScopeParam !== null || $options->globalFilters !== []) {
            throw new MappingException("{$context} cannot use tenant scope, soft delete or filters");
        }

        $bindings = $this->parseSql($mapper, $map, $discriminator, $statement, $context);
        if ($signature->returnType->className() === null) {
            throw new MappingException("{$context} requires a single entity return type");
        }
        if (count($bindings) !== count($signature->parameters)) {
            throw new MappingException("{$context} requires exactly one parameter per ID column");
        }
        foreach ($signature->parameters as $name => $type) {
            if (!isset($bindings[$name]) || !in_array($type->name, ['int', 'string'], true)) {
                throw new MappingException("{$context} requires scalar int or string key parameters");
            }
        }
        $statement->bindPrimaryKey($bindings);
    }

    /** @return array<string,string> Parameter => property in resultMap ID order. */
    private function parseSql(
        MapperIr $mapper,
        ResultMapIr $map,
        ?Discriminator $discriminator,
        StatementIr $statement,
        string $context,
    ): array {
        $name = self::IDENTIFIER;
        $sql = $statement->sql;
        $pattern = "/\ASELECT\s+(\*|{$name}(?:\s*,\s*{$name})*)\s+FROM\s+{$name}(?:\.{$name})?\s+WHERE\s+(.+)\z/is";
        if (preg_match($pattern, $sql, $parts) !== 1) {
            throw new MappingException("{$context} requires SELECT columns FROM one_table WHERE primary_key");
        }

        $columns = array_map('trim', explode(',', $parts[1]));
        if ($parts[1] !== '*' && $discriminator !== null && !in_array($discriminator->column, $columns, true)) {
            throw new MappingException("{$context} must select the discriminator column");
        }
        foreach ($discriminator?->maps() ?? [$map] as $target) {
            if ($target->hasRelations()) {
                throw new MappingException("{$context} cannot load relations");
            }
            if ($parts[1] !== '*' && array_diff($mapper->resultMapColumns($target), $columns) !== []) {
                throw new MappingException("{$context} must select all mapped columns");
            }
        }

        $params = [];
        foreach (preg_split('/\s+AND\s+/i', $parts[2]) as $predicate) {
            if (preg_match("/\A({$name})\s*=\s*:({$name})\z/", $predicate, $match) !== 1 || isset($params[$match[1]])) {
                throw new MappingException("{$context} allows only one equality per ID column");
            }
            $params[$match[1]] = $match[2];
        }

        $bindings = [];
        foreach ($map->getFields() as $field) {
            if ($field->getKind() !== FieldMapIr::KIND_ID) {
                continue;
            }
            $column = $field->getColumn();
            $param = $params[$column] ?? null;
            if ($param === null || isset($bindings[$param]) || $field->getConverter() !== null
                || !in_array($field->getCast(), [null, 'int', 'string'], true)) {
                throw new MappingException("{$context} requires a distinct scalar binding for ID column '{$column}'");
            }
            $bindings[$param] = $field->getProperty();
            unset($params[$column]);
        }
        if ($bindings === [] || $params !== []
            || array_diff(array_keys($bindings), $statement->inputs->params) !== []) {
            throw new MappingException("{$context} must bind exactly the full primary key");
        }
        return $bindings;
    }
}
