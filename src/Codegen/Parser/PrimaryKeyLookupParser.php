<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** Compile an explicit entity lookup. Ordinary SQL is never inspected for cache eligibility. */
final class PrimaryKeyLookupParser
{
    private const string IDENTIFIER = '[a-zA-Z_][a-zA-Z_0-9]*';

    public function parse(MapperIr $mapper, StatementIr $statement, string $lookup, ?string $interface): void
    {
        $id = $statement->getId();
        $context = "lookup on select '{$id}'";
        if ($lookup !== 'primaryKey') {
            throw new MapperParseException("Unknown {$context}, expected primaryKey");
        }

        $map = $mapper->getResultMap($statement->getResultMapId() ?? '');
        if ($map === null || $interface === null || !method_exists($interface, $id)
            || $statement->isReadOnly() || $statement->isNoIdentity() || $statement->isStream()
            || $statement->getSelectResultType() !== null) {
            throw new MapperParseException("{$context} requires one managed entity and a typed interface");
        }
        if ($statement->isDynamic() || $statement->getLockMode() !== null
            || $statement->getCriteriaId() !== null || $statement->getProjectionId() !== null
            || $statement->getPaginationId() !== null || $statement->getResultCacheTtl() !== null
            || $statement->getTextParams() !== [] || $statement->getTextSubstitution() !== null) {
            throw new MapperParseException("{$context} requires static SQL without locks, query options or result cache");
        }
        if ($mapper->getTenantColumn() !== null || $mapper->getSoftDeleteColumn() !== null
            || $mapper->getGlobalFilter() !== null || $statement->getTenantColumn() !== null
            || $statement->getSoftDeleteColumn() !== null || $statement->getWithDeletedParam() !== null
            || $statement->getPolicyScopeParam() !== null || $statement->getGlobalFilters() !== []) {
            throw new MapperParseException("{$context} cannot use tenant scope, soft delete or filters");
        }

        $bindings = $this->parseSql($mapper, $map, $statement, $context);
        $method = new \ReflectionMethod($interface, $id);
        $return = $method->getReturnType();
        if (!$return instanceof \ReflectionNamedType || $return->isBuiltin()) {
            throw new MapperParseException("{$context} requires a single entity return type");
        }
        if (count($bindings) !== $method->getNumberOfParameters()) {
            throw new MapperParseException("{$context} requires exactly one parameter per ID column");
        }
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!isset($bindings[$param->getName()]) || $param->isVariadic()
                || !$type instanceof \ReflectionNamedType || !in_array($type->getName(), ['int', 'string'], true)) {
                throw new MapperParseException("{$context} requires scalar int or string key parameters");
            }
        }
        $statement->setPrimaryKeyBindings($bindings);
    }

    /** Identity keys have no client component. Check again after merging XML and attributes. */
    public function validateScope(MapperIr $mapper): void
    {
        $types = [];
        $otherClient = false;
        foreach ($mapper->getStatements() as $statement) {
            $otherClient = $otherClient || $statement->getClient() !== 'default';
            if ($statement->getPrimaryKeyBindings() === []) {
                continue;
            }
            $map = $mapper->getResultMap($statement->getResultMapId());
            $type = $map->getIdentityType();
            if (isset($types[$type]) || $map->getDiscriminatorRootId() !== null) {
                throw new MapperParseException("Only one root primary key lookup is allowed for {$type}");
            }
            $types[$type] = true;
        }
        if ($types !== [] && $otherClient) {
            throw new MapperParseException('Primary key lookup requires a single default client in the mapper');
        }
    }

    /** @return array<string,string> Parameter => property in resultMap ID order. */
    private function parseSql(MapperIr $mapper, ResultMapIr $map, StatementIr $statement, string $context): array
    {
        $name = self::IDENTIFIER;
        $sql = $statement->getSql();
        $pattern = "/\ASELECT\s+(\*|{$name}(?:\s*,\s*{$name})*)\s+FROM\s+{$name}(?:\.{$name})?\s+WHERE\s+(.+)\z/is";
        if (preg_match($pattern, $sql, $parts) !== 1) {
            throw new MapperParseException("{$context} requires SELECT columns FROM one_table WHERE primary_key");
        }

        $columns = array_map('trim', explode(',', $parts[1]));
        $discriminator = $map->getDiscriminatorColumn();
        if ($parts[1] !== '*' && $discriminator !== null && !in_array($discriminator, $columns, true)) {
            throw new MapperParseException("{$context} must select the discriminator column");
        }
        foreach ([$map->getId(), ...array_values($map->getDiscriminatorCases())] as $mapId) {
            $target = $mapper->getResultMap($mapId);
            if ($target === null || $target->hasRelations()) {
                throw new MapperParseException("{$context} cannot load relations");
            }
            if ($parts[1] !== '*' && array_diff($mapper->resultMapColumns($target), $columns) !== []) {
                throw new MapperParseException("{$context} must select all mapped columns");
            }
        }

        $params = [];
        foreach (preg_split('/\s+AND\s+/i', $parts[2]) as $predicate) {
            if (preg_match("/\A({$name})\s*=\s*:({$name})\z/", $predicate, $match) !== 1 || isset($params[$match[1]])) {
                throw new MapperParseException("{$context} allows only one equality per ID column");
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
                throw new MapperParseException("{$context} requires a distinct scalar binding for ID column '{$column}'");
            }
            $bindings[$param] = $field->getProperty();
            unset($params[$column]);
        }
        if ($bindings === [] || $params !== []
            || array_diff(array_keys($bindings), $statement->getParamNames()) !== []) {
            throw new MapperParseException("{$context} must bind exactly the full primary key");
        }
        return $bindings;
    }
}
