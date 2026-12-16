<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/**
 * @phpstan-import-type MethodSignatures from InterfaceSignatureReader
 */
final class RelationStatementValidator
{
    use MapperParserHelpers;

    /** @param MethodSignatures $methodParams */
    public function validate(MapperIr $mapper, array $methodParams): void
    {
        $this->validateRelationSelectStatements($mapper, $methodParams);
        $this->validateRelationBatchStatements($mapper, $methodParams);
        $this->validateRelationOrphanRemovalByOwnerStatements($mapper, $methodParams);
        $this->validateRelationUnlinkByOwnerStatements($mapper, $methodParams);
    }

    /** @param MethodSignatures $methodParams */
    private function validateRelationSelectStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                $selectId = $relation->getSelectId();
                if ($selectId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($selectId);
                if ($statement === null) {
                    throw new MapperParseException("Unknown select statement for relation '{$relation->getProperty()}': {$selectId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException("Relation select '{$selectId}' must reference a <select> statement");
                }
                $batchId = $relation->isSelectBatch() ? ($relation->getSelectBatchId() ?? $selectId) : null;
                $this->validateSelectKey($statement, $relation, $methodParams, $batchId === $selectId);
                if ($batchId !== null) {
                    $this->validateBatchSelect($mapper, $methodParams, $relation, $statement, $batchId);
                    continue;
                }

                $returnType = $statement->getReturnType() ?? 'mixed';
                $many = in_array($returnType, ['array', 'iterable'], true);
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                    if ($returnType !== 'mixed' && !$many) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' must return array/iterable for collection '{$relation->getProperty()}'"
                        );
                    }
                } elseif ($many) {
                    throw new MapperParseException(
                        "Relation select '{$selectId}' must not return array/iterable for association '{$relation->getProperty()}'"
                    );
                }
            }
        }
    }

    /** @param MethodSignatures $methodParams */
    private function validateSelectKey(
        StatementIr $statement,
        RelationMapIr $relation,
        array $methodParams,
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
            $type = $methodParams[$id]['paramTypes'][$name] ?? null;
            if (($type !== null && (!$this->isAllowedScalarParamType($type) || $type['type'] === 'null'))
                || in_array($name, $statement->getForeachCollections(), true)) {
                throw new MapperParseException("Relation select '{$id}' parameter '{$name}' must accept a scalar column");
            }
        }
    }

    /** @param MethodSignatures $methodParams */
    private function validateBatchSelect(
        MapperIr $mapper,
        array $methodParams,
        RelationMapIr $relation,
        StatementIr $select,
        string $id,
    ): void {
        $batch = $mapper->getStatement($id);
        if ($batch === null) {
            throw new MapperParseException("Unknown batch select statement for relation '{$relation->getProperty()}': {$id}");
        }
        if ($batch->getKind() !== StatementIr::KIND_SELECT) {
            throw new MapperParseException("Relation batch select '{$id}' must reference a <select> statement");
        }
        $param = $this->validateBatchParameter($mapper, $methodParams, $batch, $relation->getBatchParam(), 'Relation batch select');
        $columns = $relation->selectColumns($select);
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
    }

    /** @param MethodSignatures $methodParams */
    private function validateRelationBatchStatements(MapperIr $mapper, array $methodParams): void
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
                    $this->validateBatchParameter($mapper, $methodParams, $statement, $param, $operation);
                }
            }
        }
    }

    /** @param MethodSignatures $methodParams */
    private function validateBatchParameter(
        MapperIr $mapper,
        array $methodParams,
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
        if ($methodParams === []) {
            return $param;
        }

        if (!isset($methodParams[$id])) {
            $method = $operation === 'Relation batch select' ? 'relation select' : $operation;
            throw new MapperParseException("Method not found in interface for {$method} '{$id}'");
        }
        $type = $methodParams[$id]['paramTypes'][$param] ?? null;
        if ($type === null) {
            throw new MapperParseException("Missing type info for parameter '{$param}' in {$id}");
        }
        if (!$this->isAllowedForeachCollectionType($type)) {
            $interface = $mapper->getInterface();
            $suffix = $interface ? " in {$interface}" : '';
            throw new MapperParseException("{$operation} '{$id}' parameter '{$param}' must be array/iterable{$suffix}");
        }

        return $param;
    }

    /** @param MethodSignatures $methodParams */
    private function validateRelationOrphanRemovalByOwnerStatements(MapperIr $mapper, array $methodParams): void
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
                $objectParams = [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$deleteByOwnerId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for orphanRemovalByOwner '{$deleteByOwnerId}'"
                        );
                    }
                    foreach ($methodInfo['paramTypes'] as $name => $typeInfo) {
                        if (!$this->isObjectParamType($typeInfo)) {
                            continue;
                        }
                        $type = $typeInfo['type'];
                        $objectParams[$name] = $type !== null ? $this->normalizeClassName($type) : null;
                    }
                }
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
                            $typeLabel = $rootType ?? 'object';
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must not use child parameter '{$root}' ({$typeLabel})"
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

    /** @param MethodSignatures $methodParams */
    private function validateRelationUnlinkByOwnerStatements(MapperIr $mapper, array $methodParams): void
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
                $objectParams = [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$unlinkByOwnerId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for unlinkByOwner '{$unlinkByOwnerId}'"
                        );
                    }
                    foreach ($methodInfo['paramTypes'] as $name => $typeInfo) {
                        if (!$this->isObjectParamType($typeInfo)) {
                            continue;
                        }
                        $type = $typeInfo['type'];
                        $objectParams[$name] = $type !== null ? $this->normalizeClassName($type) : null;
                    }
                }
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
                            $typeLabel = $rootType ?? 'object';
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must not use child parameter '{$root}' ({$typeLabel})"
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
