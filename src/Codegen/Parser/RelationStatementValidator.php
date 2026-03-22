<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\Sql\SqlNode;

final class RelationStatementValidator
{
    use MapperParserHelpers;

    public function validate(MapperIr $mapper, array $methodParams): void
    {
        $this->validateRelationSelectStatements($mapper, $methodParams);
        $this->validateRelationInsertBatchStatements($mapper, $methodParams);
        $this->validateRelationDeleteBatchStatements($mapper, $methodParams);
        $this->validateRelationDetachBatchStatements($mapper, $methodParams);
        $this->validateRelationUpdateBatchStatements($mapper, $methodParams);
        $this->validateRelationOrphanRemovalByOwnerStatements($mapper, $methodParams);
        $this->validateRelationUnlinkByOwnerStatements($mapper, $methodParams);
    }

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
                $usedParams = $this->statementUsedParams($statement);
                $paramMap = $relation->getSelectParamMap();
                if ($paramMap === null) {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException("Relation select '{$selectId}' must have exactly one parameter");
                    }
                } else {
                    if (count($usedParams) !== count($paramMap)) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' parameter mapping does not match select parameters"
                        );
                    }
                    foreach (array_keys($paramMap) as $paramName) {
                        if (!in_array($paramName, $usedParams, true)) {
                            throw new MapperParseException(
                                "Relation select '{$selectId}' parameter mapping references unknown param '{$paramName}'"
                            );
                        }
                    }
                }
                $returnType = $statement->getReturnType() ?? 'mixed';
                if ($relation->isSelectBatch()) {
                    $batchSelectId = $relation->getSelectBatchId() ?? $selectId;
                    $batchStatement = $mapper->getStatement($batchSelectId);
                    if ($batchStatement === null) {
                        throw new MapperParseException(
                            "Unknown batch select statement for relation '{$relation->getProperty()}': {$batchSelectId}"
                        );
                    }
                    if ($batchStatement->getKind() !== StatementIr::KIND_SELECT) {
                        throw new MapperParseException(
                            "Relation batch select '{$batchSelectId}' must reference a <select> statement"
                        );
                    }
                    $batchParams = $this->statementUsedParams($batchStatement);
                    $batchParam = $relation->getBatchParam();
                    if ($batchParam !== null) {
                        if ($batchParams !== [$batchParam]) {
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' must use only parameter '{$batchParam}'"
                            );
                        }
                    } else {
                        if (count($batchParams) !== 1) {
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' must have exactly one parameter"
                            );
                        }
                        $batchParam = $batchParams[0];
                    }
                    if ($methodParams !== []) {
                        $methodInfo = $methodParams[$batchSelectId] ?? null;
                        if ($methodInfo === null) {
                            throw new MapperParseException(
                                "Method not found in interface for relation select '{$batchSelectId}'"
                            );
                        }
                        $typeInfo = $batchParam !== null
                            ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                            : null;
                        if ($typeInfo === null) {
                            throw new MapperParseException(
                                "Missing type info for parameter '{$batchParam}' in {$batchSelectId}"
                            );
                        }
                        if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                            $interface = $mapper->getInterface();
                            $suffix = $interface ? " in {$interface}" : '';
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                            );
                        }
                    }
                    $batchReturnType = $batchStatement->getReturnType() ?? 'mixed';
                    if ($batchReturnType !== 'mixed' && !in_array($batchReturnType, ['array', 'iterable'], true)) {
                        throw new MapperParseException(
                            "Relation batch select '{$batchSelectId}' must return array/iterable for '{$relation->getProperty()}'"
                        );
                    }
                    $resultMapId = $batchStatement->getResultMapId();
                    if ($resultMapId === null) {
                        throw new MapperParseException(
                            "Relation batch select '{$batchSelectId}' requires a resultMap to map the key column"
                        );
                    }
                    $target = $mapper->getResultMap($resultMapId);
                    if ($target === null) {
                        throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
                    }
                    $columns = $paramMap === null
                        ? [$relation->getSelectColumn()]
                        : array_values($paramMap);
                    foreach ($columns as $column) {
                        $found = false;
                        foreach ($target->getFields() as $field) {
                            if ($field->getColumn() === $column) {
                                $found = true;
                                break;
                            }
                        }
                        if (!$found) {
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' requires column '{$column}' in resultMap '{$resultMapId}'"
                            );
                        }
                    }
                    continue;
                }
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                    if ($returnType !== 'mixed' && !in_array($returnType, ['array', 'iterable'], true)) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' must return array/iterable for collection '{$relation->getProperty()}'"
                        );
                    }
                } else {
                    if (in_array($returnType, ['array', 'iterable'], true)) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' must not return array/iterable for association '{$relation->getProperty()}'"
                        );
                    }
                }
            }
        }
    }


    private function validateRelationUpdateBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $updateBatchId = $relation->getUpdateBatchId();
                if ($updateBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($updateBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown updateBatch statement for relation '{$relation->getProperty()}': {$updateBatchId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                    throw new MapperParseException(
                        "updateBatch statement '{$updateBatchId}' must reference an <update> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getUpdateBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "updateBatch statement '{$updateBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "updateBatch statement '{$updateBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$updateBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for updateBatch '{$updateBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$updateBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "updateBatch '{$updateBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }


    private function validateRelationInsertBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $insertBatchId = $relation->getInsertBatchId();
                if ($insertBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($insertBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown insertBatch statement for relation '{$relation->getProperty()}': {$insertBatchId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                    throw new MapperParseException(
                        "insertBatch statement '{$insertBatchId}' must reference an <insert> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getInsertBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "insertBatch statement '{$insertBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "insertBatch statement '{$insertBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$insertBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for insertBatch '{$insertBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$insertBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "insertBatch '{$insertBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }


    private function validateRelationDeleteBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $deleteBatchId = $relation->getDeleteBatchId();
                if ($deleteBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($deleteBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown deleteBatch statement for relation '{$relation->getProperty()}': {$deleteBatchId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_DELETE) {
                    throw new MapperParseException(
                        "deleteBatch statement '{$deleteBatchId}' must reference a <delete> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getDeleteBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "deleteBatch statement '{$deleteBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "deleteBatch statement '{$deleteBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$deleteBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for deleteBatch '{$deleteBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$deleteBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "deleteBatch '{$deleteBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }


    private function validateRelationDetachBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $detachBatchId = $relation->getDetachBatchId();
                if ($detachBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($detachBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown detachBatch statement for relation '{$relation->getProperty()}': {$detachBatchId}"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MapperParseException(
                        "detachBatch statement '{$detachBatchId}' must reference an <update> or <delete> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getDetachBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "detachBatch statement '{$detachBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "detachBatch statement '{$detachBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$detachBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for detachBatch '{$detachBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$detachBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "detachBatch '{$detachBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }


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
                $usedParams = $this->statementUsedParams($statement);
                foreach ($usedParams as $param) {
                    [$root, $property] = $this->splitPropertyPath($param, 'orphanRemovalByOwner');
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
                $usedParams = $this->statementUsedParams($statement);
                foreach ($usedParams as $param) {
                    [$root, $property] = $this->splitPropertyPath($param, 'unlinkByOwner');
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


    private function statementUsedParams(StatementIr $statement): array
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
