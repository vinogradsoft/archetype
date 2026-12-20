<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;

final class RelationStatementValidator
{
    use PhpNames;

    public function validate(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
        foreach ($linked->queries as $query) {
            try {
                if ($query->cacheId !== null) {
                    $this->validateCachedCollection($query);
                }
                $this->validateQuery($mapper, $query);
            } catch (MappingException $error) {
                throw $error->inDefinition('resultMap', $query->parent->getId(), property: $query->property);
            }
        }
        $this->validateRelationBatchStatements($linked);
        $this->validateRelationOrphanRemovalByOwnerStatements($mapper);
        $this->validateRelationUnlinkByOwnerStatements($mapper);
    }

    private function validateCachedCollection(RelationQuery $query): void
    {
        $name = RelationQuery::key($query->parent, $query->relation);
        $target = $query->target;
        foreach ([$query->select, $query->batchSelect] as $select) {
            if ($select === null) {
                continue;
            }
            if ($select->select->lockMode !== null) {
                throw new MappingException("Cached collection '{$name}' cannot use locking select '{$select->id}'");
            }
            if ($select->select->stream) {
                throw new MappingException("Cached collection '{$name}' cannot use streaming select '{$select->id}'");
            }
            if ($select->resultMapId === null) {
                throw new MappingException("Cached collection '{$name}' requires a select with resultMap");
            }
        }
        if ($query->batchSelect !== null && $query->select->resultMapId !== $query->batchSelect->resultMapId) {
            throw new MappingException(
                "Cached collection '{$name}' and batch select '{$query->batchSelect->id}' must use the same resultMap"
            );
        }
        foreach ([...$target->getAssociations(), ...$target->getCollections()] as $relation) {
            if ($relation->getSelectId() === null) {
                throw new MappingException(
                    "cached collection relation '{$name}' requires target resultMap '{$target->getId()}' "
                    . "to use select-based nested relations only"
                );
            }
        }
    }

    private function validateQuery(MapperIr $mapper, RelationQuery $query): void
    {
        $statement = $query->select;
        $id = $statement->id;
        $relation = $query->relation;
        $property = $query->property;
        $target = $query->target;
        if ($query->batchSelect !== $statement) {
            $this->validateSelectKey($statement);
        }
        if ($query->batchSelect !== null) {
            $this->validateBatchSelect($mapper, $query);
        } else {
            if ($relation->isLazy()) {
                $this->validateLazyTarget($relation, $target);
            }
            $returnType = $statement->getReturnType() ?? 'mixed';
            $many = in_array($returnType, ['array', 'iterable'], true);
            if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                if ($returnType !== 'mixed' && !$many) {
                    throw new MappingException(
                        "Relation select '{$id}' must return array/iterable for collection '{$property}'"
                    );
                }
            } elseif ($many) {
                throw new MappingException(
                    "Relation select '{$id}' must not return array/iterable for association '{$property}'"
                );
            }
        }
    }

    private function validateLazyTarget(RelationMapIr $relation, ?ResultMapIr $target): void
    {
        $property = $relation->getProperty();
        if ($target === null) {
            throw new MappingException("lazy relation '{$property}' requires select with resultMap");
        }
        if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION && $target->hasDiscriminator()) {
            throw new MappingException("lazy association '{$property}' requires a target without a discriminator");
        }
        if ($target->hasRelations()) {
            throw new MappingException(
                "lazy relation '{$property}' requires target resultMap '{$target->getId()}' without relations"
            );
        }
    }

    private function validateSelectKey(StatementIr $statement): void
    {
        $id = $statement->id;
        $params = $statement->getParamOrder();
        foreach ($params as $name) {
            $type = $statement->signature?->parameters[$name] ?? null;
            if (($type !== null && (!$type->acceptsScalarBinding() || $type->name === 'null'))
                || in_array($name, array_keys($statement->inputs->foreachCollections), true)) {
                throw new MappingException("Relation select '{$id}' parameter '{$name}' must accept a scalar column");
            }
        }
    }

    private function validateBatchSelect(MapperIr $mapper, RelationQuery $query): void
    {
        $batch = $query->batchSelect;
        $id = $batch->id;
        $relation = $query->relation;
        $columns = $query->columns;
        $param = $this->validateBatchParameter($mapper, $batch, $relation->getBatchParam(), 'Relation batch select');
        foreach ($batch->inputs->foreachCollections[$param] ?? [] as $path => $member) {
            if (count($columns) === 1 && $member !== null) {
                throw new MappingException(
                    "Relation batch select '{$id}' cannot bind '{$path}'. Bind the scalar item directly."
                );
            }
            if (count($columns) > 1 && ($member === null || !isset($columns[$member]))) {
                throw new MappingException(
                    "Relation batch select '{$id}' cannot bind '{$path}'. Expected a key member from "
                    . implode(', ', array_keys($columns))
                );
            }
        }
        if (!in_array($batch->getReturnType() ?? 'mixed', ['mixed', 'array', 'iterable'], true)) {
            throw new MappingException(
                "Relation batch select '{$id}' must return array/iterable for '{$relation->getProperty()}'"
            );
        }
        $target = $query->target;
        if ($target === null) {
            throw new MappingException("Relation batch select '{$id}' requires a resultMap to map the key column");
        }
        $mapId = $target->getId();
        $available = $mapper->resultMapColumns($target);
        foreach ($columns as $column) {
            if (!in_array($column, $available, true)) {
                throw new MappingException("Relation batch select '{$id}' requires column '{$column}' in resultMap '{$mapId}'");
            }
        }
    }

    private function validateRelationBatchStatements(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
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
                        throw new MappingException(
                            "Unknown {$operation} statement for relation '{$relation->getProperty()}': {$id}"
                        );
                    }
                    if (!in_array($statement->kind, $kinds, true)) {
                        $article = $kinds[0] === StatementIr::KIND_DELETE ? 'a' : 'an';
                        $expected = implode('> or <', $kinds);
                        throw new MappingException(
                            "{$operation} statement '{$id}' must reference {$article} <{$expected}> statement"
                        );
                    }
                    if ($operation === 'insertBatch' && array_any(
                        $linked->graph->targets($resultMap, $relation),
                        static fn(ResultMapIr $target): bool => $target->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED
                    )) {
                        throw new MappingException(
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
        $id = $statement->id;
        $label = $operation === 'Relation batch select' ? $operation : "{$operation} statement";
        $usedParams = $statement->getParamOrder();
        if ($batchParam !== null && $usedParams !== [$batchParam]) {
            throw new MappingException("{$label} '{$id}' must use only parameter '{$batchParam}'");
        }
        if (count($usedParams) !== 1) {
            throw new MappingException("{$label} '{$id}' must have exactly one parameter");
        }
        $param = $usedParams[0];
        $signature = $statement->signature;
        if ($signature !== null && !$signature->parameters[$param]->acceptsCollection()) {
            $interface = $mapper->getInterface()?->name;
            $suffix = $interface ? " in {$interface}" : '';
            throw new MappingException("{$operation} '{$id}' parameter '{$param}' must be array/iterable{$suffix}");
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
                    throw new MappingException(
                        "Unknown orphanRemovalByOwner statement for relation '{$relation->getProperty()}': {$deleteByOwnerId}"
                    );
                }
                if ($statement->kind !== StatementIr::KIND_DELETE) {
                    throw new MappingException(
                        "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference a <delete> statement"
                    );
                }
                $objectParams = $statement->signature?->objectParameters() ?? [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                $ownerFields = [];
                foreach ($resultMap->getFields() as $field) {
                    $ownerFields[$field->getProperty()] = true;
                }
                $writeMapColumns = [];
                $writeMapId = $statement->write?->writeMapId;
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
                    [$root, $property] = PropertyPath::split($param, 'orphanRemovalByOwner');
                    if (array_key_exists($root, $objectParams)) {
                        $rootType = $objectParams[$root];
                        if ($rootType !== $ownerType) {
                            throw new MappingException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must not use child parameter '{$root}' ({$rootType})"
                            );
                        }
                        if ($property !== null && !isset($ownerFields[$property])) {
                            throw new MappingException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        if ($property === null) {
                            throw new MappingException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must use owner property for '{$root}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null && $objectParams === []) {
                        if (!isset($ownerFields[$property])) {
                            throw new MappingException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null) {
                        throw new MappingException(
                            "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference owner parameter '{$root}'"
                        );
                    }
                    if (isset($ownerFields[$root]) || isset($writeMapColumns[$root])) {
                        continue;
                    }
                    throw new MappingException(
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
                    throw new MappingException(
                        "Unknown unlinkByOwner statement for relation '{$relation->getProperty()}': {$unlinkByOwnerId}"
                    );
                }
                $kind = $statement->kind;
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MappingException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' must reference an <update> or <delete> statement"
                    );
                }
                $objectParams = $statement->signature?->objectParameters() ?? [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                $ownerFields = [];
                foreach ($resultMap->getFields() as $field) {
                    $ownerFields[$field->getProperty()] = true;
                }
                $writeMapColumns = [];
                $writeMapId = $statement->write?->writeMapId;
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
                    [$root, $property] = PropertyPath::split($param, 'unlinkByOwner');
                    if (array_key_exists($root, $objectParams)) {
                        $rootType = $objectParams[$root];
                        if ($rootType !== $ownerType) {
                            throw new MappingException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must not use child parameter '{$root}' ({$rootType})"
                            );
                        }
                        if ($property !== null && !isset($ownerFields[$property])) {
                            throw new MappingException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        if ($property === null) {
                            throw new MappingException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must use owner property for '{$root}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null && $objectParams === []) {
                        if (!isset($ownerFields[$property])) {
                            throw new MappingException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null) {
                        throw new MappingException(
                            "unlinkByOwner statement '{$unlinkByOwnerId}' must reference owner parameter '{$root}'"
                        );
                    }
                    if (isset($ownerFields[$root]) || isset($writeMapColumns[$root])) {
                        continue;
                    }
                    throw new MappingException(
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
            ...$statement->inputs->params,
            ...array_keys($statement->inputs->foreachCollections),
            ...$statement->inputs->bindParams,
            ...$statement->inputs->testParams,
        ];
        if ($statement->write?->bulkParam !== null) {
            $used[] = $statement->write->bulkParam;
        }
        return array_values(array_unique($used));
    }
}
