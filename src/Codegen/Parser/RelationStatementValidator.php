<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Generator\Planner\RelationQuery;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class RelationStatementValidator
{
    use MapperParserHelpers;

    /** @return array<string, RelationQuery> */
    public function validate(MapperIr $mapper): array
    {
        $queries = [];
        foreach ($mapper->getResultMaps() as $parent) {
            foreach (array_merge($parent->getAssociations(), $parent->getCollections()) as $relation) {
                if ($relation->getSelectId() === null) {
                    if ($relation->isLazy()) {
                        throw new MapperParseException("lazy relation '{$relation->getProperty()}' requires select");
                    }
                    continue;
                }
                $queries[RelationQuery::key($parent, $relation)] = $this->link($mapper, $parent, $relation);
            }
        }
        $this->validateRelationBatchStatements($mapper);
        $this->validateRelationOrphanRemovalByOwnerStatements($mapper);
        $this->validateRelationUnlinkByOwnerStatements($mapper);
        return $queries;
    }

    private function link(MapperIr $mapper, ResultMapIr $parent, RelationMapIr $relation): RelationQuery
    {
        $id = $relation->getSelectId() ?? throw new \LogicException('Missing secondary select');
        $property = $relation->getProperty();
        $statement = $mapper->getStatement($id)
            ?? throw new MapperParseException("Unknown select statement for relation '{$property}': {$id}");
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            throw new MapperParseException("Relation select '{$id}' must reference a <select> statement");
        }
        $batchId = $relation->isSelectBatch() ? ($relation->getSelectBatchId() ?? $id) : null;
        $this->validateSelectKey($statement, $relation, $batchId === $id);
        $columns = $relation->selectColumns($statement);
        $batch = null;
        if ($batchId !== null) {
            [$batch, $target] = $this->validateBatchSelect($mapper, $relation, $columns, $batchId);
        } else {
            $mapId = $statement->getResultMapId();
            $target = $mapId === null ? null : $mapper->getResultMap($mapId)
                ?? throw new MapperParseException("Unknown resultMap id: {$mapId}");
            if ($relation->isLazy()) {
                $this->validateLazyTarget($relation, $target);
            }
            $returnType = $statement->getReturnType() ?? 'mixed';
            $many = in_array($returnType, ['array', 'iterable'], true);
            if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                if ($returnType !== 'mixed' && !$many) {
                    throw new MapperParseException(
                        "Relation select '{$id}' must return array/iterable for collection '{$property}'"
                    );
                }
            } elseif ($many) {
                throw new MapperParseException(
                    "Relation select '{$id}' must not return array/iterable for association '{$property}'"
                );
            }
        }
        return new RelationQuery($mapper, $parent, $relation, $statement, $batch, $target, $columns);
    }

    private function validateLazyTarget(RelationMapIr $relation, ?ResultMapIr $target): void
    {
        $property = $relation->getProperty();
        if ($target === null) {
            throw new MapperParseException("lazy relation '{$property}' requires select with resultMap");
        }
        if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION && $target->hasDiscriminator()) {
            throw new MapperParseException("lazy association '{$property}' requires a target without a discriminator");
        }
        if ($target->hasRelations()) {
            throw new MapperParseException(
                "lazy relation '{$property}' requires target resultMap '{$target->getId()}' without relations"
            );
        }
    }

    private function validateSelectKey(
        StatementIr $statement,
        RelationMapIr $relation,
        bool $takesKeyList,
    ): void {
        // The loader calls the complete method, including implicit tenant/filter arguments.
        $id = $statement->getId();
        $params = $statement->getParamOrder();
        $mapping = $relation->getSelectParamMap();
        if ($mapping === null) {
            if (count($params) !== 1) {
                throw new MapperParseException("Relation select '{$id}' must have exactly one parameter");
            }
        } else {
            if (count($params) !== count($mapping)) {
                throw new MapperParseException("Relation select '{$id}' parameter mapping does not match select parameters");
            }
            foreach (array_keys($mapping) as $name) {
                if (!in_array($name, $params, true)) {
                    throw new MapperParseException("Relation select '{$id}' parameter mapping references unknown param '{$name}'");
                }
            }
        }
        if ($takesKeyList) {
            return;
        }
        foreach ($params as $name) {
            $type = $statement->getMethodSignature()?->parameters[$name] ?? null;
            if (($type !== null && (!$type->acceptsScalarBinding() || $type->name === 'null'))
                || in_array($name, $statement->getForeachCollections(), true)) {
                throw new MapperParseException("Relation select '{$id}' parameter '{$name}' must accept a scalar column");
            }
        }
    }

    /**
     * @param array<string, string> $columns
     * @return array{StatementIr, ResultMapIr}
     */
    private function validateBatchSelect(
        MapperIr $mapper,
        RelationMapIr $relation,
        array $columns,
        string $id,
    ): array {
        $batch = $mapper->getStatement($id);
        if ($batch === null) {
            throw new MapperParseException("Unknown batch select statement for relation '{$relation->getProperty()}': {$id}");
        }
        if ($batch->getKind() !== StatementIr::KIND_SELECT) {
            throw new MapperParseException("Relation batch select '{$id}' must reference a <select> statement");
        }
        $param = $this->validateBatchParameter($mapper, $batch, $relation->getBatchParam(), 'Relation batch select');
        foreach ($batch->getForeachItemBindings($param) as $path => $member) {
            if (count($columns) === 1 && $member !== null) {
                throw new MapperParseException(
                    "Relation batch select '{$id}' cannot bind '{$path}'. Bind the scalar item directly."
                );
            }
            if (count($columns) > 1 && ($member === null || !isset($columns[$member]))) {
                throw new MapperParseException(
                    "Relation batch select '{$id}' cannot bind '{$path}'. Expected a key member from "
                    . implode(', ', array_keys($columns))
                );
            }
        }
        if (!in_array($batch->getReturnType() ?? 'mixed', ['mixed', 'array', 'iterable'], true)) {
            throw new MapperParseException(
                "Relation batch select '{$id}' must return array/iterable for '{$relation->getProperty()}'"
            );
        }
        $mapId = $batch->getResultMapId();
        if ($mapId === null) {
            throw new MapperParseException("Relation batch select '{$id}' requires a resultMap to map the key column");
        }
        $target = $mapper->getResultMap($mapId) ?? throw new MapperParseException("Unknown resultMap id: {$mapId}");
        $available = $mapper->resultMapColumns($target);
        foreach ($columns as $column) {
            if (!in_array($column, $available, true)) {
                throw new MapperParseException("Relation batch select '{$id}' requires column '{$column}' in resultMap '{$mapId}'");
            }
        }
        return [$batch, $target];
    }

    private function validateRelationBatchStatements(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $operations = [
                    'insertBatch' => [$relation->getInsertBatchId(), $relation->getInsertBatchParam(), [StatementIr::KIND_INSERT]],
                    'deleteBatch' => [$relation->getDeleteBatchId(), $relation->getDeleteBatchParam(), [StatementIr::KIND_DELETE]],
                    'detachBatch' => [$relation->getDetachBatchId(), $relation->getDetachBatchParam(), [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE]],
                    'updateBatch' => [$relation->getUpdateBatchId(), $relation->getUpdateBatchParam(), [StatementIr::KIND_UPDATE]],
                ];
                foreach ($operations as $operation => [$id, $param, $kinds]) {
                    if ($id === null) {
                        continue;
                    }
                    $statement = $mapper->getStatement($id);
                    if ($statement === null) {
                        throw new MapperParseException(
                            "Unknown {$operation} statement for relation '{$relation->getProperty()}': {$id}"
                        );
                    }
                    if (!in_array($statement->getKind(), $kinds, true)) {
                        $article = $kinds[0] === StatementIr::KIND_DELETE ? 'a' : 'an';
                        $expected = implode('> or <', $kinds);
                        throw new MapperParseException(
                            "{$operation} statement '{$id}' must reference {$article} <{$expected}> statement"
                        );
                    }
                    if ($operation === 'insertBatch' && array_any(
                        $mapper->relationTargets($relation),
                        static fn(ResultMapIr $target): bool => $target->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED
                    )) {
                        throw new MapperParseException(
                            "insertBatch '{$id}' cannot assign generated IDs to individual children of '{$relation->getProperty()}'"
                        );
                    }
                    $this->validateBatchParameter($mapper, $statement, $param, $operation);
                }
            }
        }
    }

    private function validateBatchParameter(
        MapperIr $mapper,
        StatementIr $statement,
        ?string $batchParam,
        string $operation,
    ): string {
        $id = $statement->getId();
        $label = $operation === 'Relation batch select' ? $operation : "{$operation} statement";
        $usedParams = $statement->getParamOrder();
        if ($batchParam !== null && $usedParams !== [$batchParam]) {
            throw new MapperParseException("{$label} '{$id}' must use only parameter '{$batchParam}'");
        }
        if (count($usedParams) !== 1) {
            throw new MapperParseException("{$label} '{$id}' must have exactly one parameter");
        }
        $param = $usedParams[0];
        $signature = $statement->getMethodSignature();
        if ($signature !== null && !$signature->parameters[$param]->acceptsCollection()) {
            $interface = $mapper->getInterface()?->name;
            $suffix = $interface ? " in {$interface}" : '';
            throw new MapperParseException("{$operation} '{$id}' parameter '{$param}' must be array/iterable{$suffix}");
        }

        return $param;
    }

    private function validateRelationOrphanRemovalByOwnerStatements(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $deleteByOwnerId = $relation->getOrphanRemovalByOwnerId();
                if ($deleteByOwnerId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($deleteByOwnerId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown orphanRemovalByOwner statement for relation '{$relation->getProperty()}': {$deleteByOwnerId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_DELETE) {
                    throw new MapperParseException(
                        "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference a <delete> statement"
                    );
                }
                $objectParams = $statement->getMethodSignature()?->objectParameters() ?? [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                $ownerFields = [];
                foreach ($resultMap->getFields() as $field) {
                    $ownerFields[$field->getProperty()] = true;
                }
                $writeMapColumns = [];
                $writeMapId = $statement->getWriteMapId();
                if ($writeMapId !== null) {
                    $writeMap = $mapper->getWriteMap($writeMapId);
                    if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === $ownerType) {
                        foreach ($writeMap->getFields() as $field) {
                            $writeMapColumns[$field->getColumn()] = true;
                        }
                    }
                }
                $usedParams = $this->ownerArgumentPaths($statement);
                foreach ($usedParams as $param) {
                    [$root, $property] = SqlTextProcessor::validatePropertyPath($param, 'orphanRemovalByOwner');
                    if (array_key_exists($root, $objectParams)) {
                        $rootType = $objectParams[$root];
                        if ($rootType !== $ownerType) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must not use child parameter '{$root}' ({$rootType})"
                            );
                        }
                        if ($property !== null && !isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        if ($property === null) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must use owner property for '{$root}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null && $objectParams === []) {
                        if (!isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null) {
                        throw new MapperParseException(
                            "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference owner parameter '{$root}'"
                        );
                    }
                    if (isset($ownerFields[$root]) || isset($writeMapColumns[$root])) {
                        continue;
                    }
                    throw new MapperParseException(
                        "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unsupported parameter '{$root}'"
                    );
                }
            }
        }
    }

    private function validateRelationUnlinkByOwnerStatements(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                    continue;
                }
                $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
                if ($unlinkByOwnerId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown unlinkByOwner statement for relation '{$relation->getProperty()}': {$unlinkByOwnerId}"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MapperParseException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' must reference an <update> or <delete> statement"
                    );
                }
                $objectParams = $statement->getMethodSignature()?->objectParameters() ?? [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                $ownerFields = [];
                foreach ($resultMap->getFields() as $field) {
                    $ownerFields[$field->getProperty()] = true;
                }
                $writeMapColumns = [];
                $writeMapId = $statement->getWriteMapId();
                if ($writeMapId !== null) {
                    $writeMap = $mapper->getWriteMap($writeMapId);
                    if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === $ownerType) {
                        foreach ($writeMap->getFields() as $field) {
                            $writeMapColumns[$field->getColumn()] = true;
                        }
                    }
                }
                $usedParams = $this->ownerArgumentPaths($statement);
                foreach ($usedParams as $param) {
                    [$root, $property] = SqlTextProcessor::validatePropertyPath($param, 'unlinkByOwner');
                    if (array_key_exists($root, $objectParams)) {
                        $rootType = $objectParams[$root];
                        if ($rootType !== $ownerType) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must not use child parameter '{$root}' ({$rootType})"
                            );
                        }
                        if ($property !== null && !isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        if ($property === null) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must use owner property for '{$root}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null && $objectParams === []) {
                        if (!isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null) {
                        throw new MapperParseException(
                            "unlinkByOwner statement '{$unlinkByOwnerId}' must reference owner parameter '{$root}'"
                        );
                    }
                    if (isset($ownerFields[$root]) || isset($writeMapColumns[$root])) {
                        continue;
                    }
                    throw new MapperParseException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' uses unsupported parameter '{$root}'"
                    );
                }
            }
        }
    }

    /** @return list<string> */
    private function ownerArgumentPaths(StatementIr $statement): array
    {
        $used = [
            ...$statement->getParamNames(),
            ...$statement->getForeachCollections(),
            ...$statement->getBindParams(),
            ...$statement->getTestParams(),
        ];
        if ($statement->getBulkParam() !== null) {
            $used[] = $statement->getBulkParam();
        }
        return array_values(array_unique($used));
    }
}
