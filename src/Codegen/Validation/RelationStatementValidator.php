<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\CollectionKeyComparison;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\SqlTemplate;
use Archetype\Sql\SqlBoundSelect;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;

final class RelationStatementValidator
{
    public function validate(LinkedMapping $linked): void
    {
        foreach ($linked->queries as $query) {
            try {
                if ($query->relation->getKind() === RelationMapIr::KIND_ASSOCIATION
                    && $query->batchSelect !== $query->select
                    && isset($linked->features->collectionSelects[$query->select->id])) {
                    throw new MappingException("Relation select '{$query->select->id}' cannot return both one object and a collection");
                }
                if ($query->cacheId !== null) {
                    $this->validateCachedCollection($query);
                }
                $this->validateQuery($linked, $query);
                if ($query->relation->exactInteger && !CollectionKeyComparison::supports($query)) {
                    throw new MappingException(
                        "Collection '{$query->property}' cannot prove exactInteger for '{$query->source->id}'. "
                        . 'Use direct integer equalities and matching IN or return a batchPositionColumn.'
                    );
                }
            } catch (MappingException $error) {
                throw $error->inDefinition('resultMap', $query->parent->getId(), property: $query->property);
            }
        }
        $this->validateRelationBatchStatements($linked);
        $this->validateRelationOrphanRemovalByOwnerStatements($linked);
        $this->validateRelationUnlinkByOwnerStatements($linked);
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

    private function validateQuery(LinkedMapping $linked, RelationQuery $query): void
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
            $this->validateBatchSelect($linked, $query);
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

    private function validateBatchSelect(LinkedMapping $linked, RelationQuery $query): void
    {
        $batch = $query->batchSelect;
        $id = $batch->id;
        $relation = $query->relation;
        $columns = $query->columns;
        $param = $this->validateBatchParameter($linked->mapper, $batch, $relation->getBatchParam(), 'Relation batch select');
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
        if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
            $single = $query->select;
            if ($single->resultMapId !== $mapId || $single->client !== $batch->client) {
                throw new MappingException("Collection '{$query->property}' and batch select '{$id}' must use the same resultMap and client");
            }
            if ($single->profile !== $batch->profile || $single->tenantColumn !== $batch->tenantColumn
                || $single->select->softDeleteColumn !== $batch->select->softDeleteColumn
                || $single->select->globalFilters !== $batch->select->globalFilters) {
                throw new MappingException("Collection '{$query->property}' and batch select '{$id}' must use the same visibility");
            }
            if ($single !== $batch && !in_array($single->getReturnType() ?? 'mixed', ['mixed', 'array', 'iterable'], true)) {
                throw new MappingException("Collection select '{$single->id}' must return array/iterable");
            }
            $position = $relation->batchPositionColumn;
            if ($position !== null) {
                $names = $this->batchColumns($linked, $target, '', []);
                foreach ([...$names, ...array_values($columns)] as $column) {
                    if (strcasecmp($column, $position) === 0) {
                        throw new MappingException("batchPositionColumn '{$position}' in '{$id}' conflicts with column '{$column}'");
                    }
                }
                $sql = $batch->sqlNodes === null ? $batch->sql : SqlTemplate::forValidation($batch->sqlNodes);
                $projection = SqlBoundSelect::parse($sql, allowOtherFilters: true)?->columns;
                if ($projection !== null && !isset($projection[$position])) {
                    throw new MappingException("Batch select '{$id}' must project batchPositionColumn '{$position}'");
                }
                return;
            }
            if (!$relation->exactInteger) {
                $name = RelationQuery::key($query->parent, $relation);
                throw new MappingException(
                    "Collection '{$name}' batch select '{$id}' must return a batchPositionColumn or declare "
                    . 'keyComparison="exactInteger" for direct integer IN. Otherwise use a single-owner select.'
                );
            }
        }
        $available = $linked->resultColumns[$mapId]->properties;
        foreach ($columns as $column) {
            if (!isset($available[$column])) {
                throw new MappingException("Relation batch select '{$id}' requires column '{$column}' in resultMap '{$mapId}'");
            }
        }
    }

    /**
     * Include all prefixed columns consumed by joined children, even when the
     * batch itself has no cache. A secondary select starts its own result set.
     * @param array<string,true> $path
     * @return list<string>
     */
    private function batchColumns(LinkedMapping $linked, ResultMapIr $map, string $prefix, array $path): array
    {
        $id = $map->getId();
        if (isset($path[$id])) {
            return [];
        }
        $path[$id] = true;
        $cases = $linked->discriminators[$id] ?? null;
        $names = array_map(static fn(string $column): string => $prefix . $column,
            MapColumns::rowNames($map, $cases, $linked->resultColumns, $linked->queries));
        foreach ($cases?->maps() ?? [$map] as $case) {
            foreach ([...$case->getAssociations(), ...$case->getCollections()] as $child) {
                $joined = $child->getJoinedResultMapId();
                if ($joined !== null && isset($linked->resultColumns[$joined])) {
                    array_push($names, ...$this->batchColumns(
                        $linked, $linked->resultColumns[$joined]->map, $prefix . $child->getColumnPrefix(), $path,
                    ));
                }
            }
        }
        return $names;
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
                    if ($operation === 'insertBatch' && $statement->insert?->upsert !== null) {
                        throw (new MappingException(
                            "insertBatch '{$id}' cannot confirm individual children of '{$relation->getProperty()}' after UPSERT. "
                            . 'Use a separate insert for each child.'
                        ))->inStatement($statement);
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
                    OwnedBatchPolicyValidator::validate($linked, $resultMap, $relation, $operation, $statement);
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
        $suffix = $interface === null ? '' : " in {$interface}";
            throw new MappingException("{$operation} '{$id}' parameter '{$param}' must be array/iterable{$suffix}");
        }

        return $param;
    }

    private function validateRelationOrphanRemovalByOwnerStatements(LinkedMapping $linked): void
    {
        foreach ($linked->mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $deleteByOwnerId = $relation->getOrphanRemovalByOwnerId();
                if ($deleteByOwnerId === null) {
                    continue;
                }
                $statement = $linked->statements[$deleteByOwnerId]->statement ?? null;
                if ($statement === null) {
                    throw (new MappingException(
                        "Unknown orphanRemovalByOwner statement for relation '{$relation->getProperty()}': {$deleteByOwnerId}"
                    ))->inDefinition('resultMap', $resultMap->getId(), property: $relation->getProperty());
                }
                if ($statement->kind !== StatementIr::KIND_DELETE) {
                    throw (new MappingException(
                        "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference a <delete> statement"
                    ))->inStatement($statement);
                }
                $this->validateOwnerArguments($linked, $resultMap, $statement, 'orphanRemovalByOwner');
            }
        }
    }

    private function validateRelationUnlinkByOwnerStatements(LinkedMapping $linked): void
    {
        foreach ($linked->mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                    continue;
                }
                $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
                if ($unlinkByOwnerId === null) {
                    continue;
                }
                $statement = $linked->statements[$unlinkByOwnerId]->statement ?? null;
                if ($statement === null) {
                    throw (new MappingException(
                        "Unknown unlinkByOwner statement for relation '{$relation->getProperty()}': {$unlinkByOwnerId}"
                    ))->inDefinition('resultMap', $resultMap->getId(), property: $relation->getProperty());
                }
                $kind = $statement->kind;
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw (new MappingException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' must reference an <update> or <delete> statement"
                    ))->inStatement($statement);
                }
                $this->validateOwnerArguments($linked, $resultMap, $statement, 'unlinkByOwner');
            }
        }
    }

    private function validateOwnerArguments(
        LinkedMapping $linked,
        ResultMapIr $owner,
        StatementIr $statement,
        string $operation,
    ): void {
        $context = "{$operation} statement '{$statement->id}'";
        $objects = $statement->signature?->objectParameters() ?? [];
        $type = $linked->resultColumns[$owner->getId()]->type;
        $write = $linked->writeFor($statement->id, $owner);
        try {
            foreach ($this->ownerArgumentPaths($statement) as $param) {
                if ($param === $statement->tenantParam || $param === $statement->write?->auditActorParam) {
                    continue;
                }
                [$root, $property] = PropertyPath::split($param, $context);
                if (isset($objects[$root])) {
                    if ($objects[$root] !== $type) {
                        throw new MappingException("{$context} must not use child parameter '{$root}' ({$objects[$root]})");
                    }
                    if ($property === null) {
                        throw new MappingException("{$context} must use owner property for '{$root}'");
                    }
                } elseif ($property !== null && $objects !== []) {
                    throw new MappingException("{$context} must reference owner parameter '{$root}'");
                }

                if ($property !== null) {
                    if ($owner->findField($property) === null) {
                        throw new MappingException("{$context} uses unknown owner property '{$property}'");
                    }
                    continue;
                }
                // Bare names may be direct write columns. A nested path cannot stand in for an owner field.
                $path = $write->properties[$root] ?? null;
                if ($owner->findField($root) === null && ($path === null || isset($write->nested[$path]))) {
                    throw new MappingException("{$context} uses unsupported parameter '{$root}'");
                }
            }
        } catch (MappingException $error) {
            throw $error->inStatement($statement);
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
