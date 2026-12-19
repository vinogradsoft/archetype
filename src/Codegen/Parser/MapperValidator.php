<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Runtime\SqlHelper;

final class MapperValidator
{
    use MapperParserHelpers;

    /** @param list<array{StatementIr,string}> $lookups */
    public function validate(MapperIr $mapper, array $lookups = [], bool $complete = false): WriteGraphPlan
    {
        $this->validateDiscriminators($mapper);
        $parser = new PrimaryKeyLookupParser();
        foreach ($lookups as [$statement, $lookup]) {
            if ($mapper->getStatement($statement->getId()) === $statement) {
                $parser->parse($mapper, $statement, $lookup);
            }
        }
        InterfaceParamValidator::bindSignatures($mapper);

        // Partial graph methods depend on the linked signature, including the fields argument.
        $graph = new WriteGraphPlan($mapper);
        (new NameCollisionValidator())->validate($mapper, $graph);
        $this->validateMapper($mapper);
        InterfaceParamValidator::validate($mapper);
        (new ReturnTypeValidator())->validate($mapper);
        (new RelationStatementValidator())->validate($mapper);
        $parser->validateScope($mapper);
        if ($complete) {
            $mapper->repositoryStatements();
            $mapper->seal();
        }
        return $graph;
    }

    private function validateMapper(MapperIr $mapper): void
    {
        $tenantColumn = $mapper->getTenantColumn();
        $tenantParam = $mapper->getTenantParam();
        if (($tenantColumn !== null) !== ($tenantParam !== null)) {
            throw new MapperParseException(
                'tenantColumn and tenantParam must be configured together'
            );
        }

        $auditCreatedBy = $mapper->getAuditCreatedByColumn();
        $auditUpdatedBy = $mapper->getAuditUpdatedByColumn();
        $auditActorParam = $mapper->getAuditActorParam();
        if (($auditCreatedBy !== null || $auditUpdatedBy !== null) && $auditActorParam === null) {
            throw new MapperParseException(
                'auditActorParam is required when auditCreatedByColumn/auditUpdatedByColumn is configured'
            );
        }
        if ($auditActorParam !== null && $auditCreatedBy === null && $auditUpdatedBy === null) {
            throw new MapperParseException(
                'auditActorParam requires auditCreatedByColumn or auditUpdatedByColumn'
            );
        }

        foreach ($mapper->getCriteriaList() as $criteria) {
            $resultMapId = $criteria->getResultMapId();
            if ($mapper->getResultMap($resultMapId) === null) {
                throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
            }
        }

        foreach ($mapper->getProjectionList() as $projection) {
            $resultMapId = $projection->getResultMapId();
            if ($resultMapId !== null && $mapper->getResultMap($resultMapId) === null) {
                throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
            }
            if ($resultMapId !== null) {
                $resultMap = $mapper->getResultMap($resultMapId);
                if ($resultMap !== null) {
                    $columns = array_flip($mapper->resultMapColumns($resultMap));
                    foreach ($projection->getFields() as $field) {
                        $alias = $field->getName();
                        if (!isset($columns[$alias])) {
                            throw new MapperParseException(
                                "projection '{$projection->getId()}' field '{$field->getName()}' not mapped in resultMap '{$resultMapId}'"
                            );
                        }
                    }
                    foreach ($projection->getAggregates() as $agg) {
                        $alias = $agg->getName();
                        if (!isset($columns[$alias])) {
                            throw new MapperParseException(
                                "projection '{$projection->getId()}' aggregate '{$alias}' not mapped in resultMap '{$resultMapId}'"
                            );
                        }
                    }
                }
            }
        }

        foreach ($mapper->getWriteMaps() as $writeMap) {
            $propertyMapId = $writeMap->getPropertyMapId();
            if ($propertyMapId !== null && $mapper->getPropertyMap($propertyMapId) === null) {
                throw new MapperParseException("Unknown propertyMap id: {$propertyMapId}");
            }
        }

        $this->validateEmbeddables($mapper);

        foreach ($mapper->getStatements() as $statement) {
            $writeMapId = $statement->getWriteMapId();
            if ($writeMapId !== null && $mapper->getWriteMap($writeMapId) === null) {
                throw new MapperParseException("Unknown writeMap id: {$writeMapId}");
            }
            if ($statement->getBindNames() !== []) {
                $policyParams = [
                    $statement->getTenantParam(), $statement->getWithDeletedParam(), $statement->getPolicyScopeParam(),
                    ...$statement->getAuditBindParams(), ...$statement->getGlobalFilterParams(),
                ];
                foreach ($policyParams as $param) {
                    if ($param !== null && in_array(explode('.', $param, 2)[0], $statement->getBindNames(), true)) {
                        throw new MapperParseException("Bind name collides with policy parameter '{$param}' in {$statement->getId()}");
                    }
                }
            }

            $id = $statement->getResultMapId();
            $criteriaId = $statement->getCriteriaId();
            $projectionId = $statement->getProjectionId();
            $paginationId = $statement->getPaginationId();
            if ($criteriaId !== null) {
                $criteria = $mapper->getCriteria($criteriaId);
                if ($criteria === null) {
                    throw new MapperParseException("Unknown criteria id: {$criteriaId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException('criteria is only allowed for <select>');
                }
                if ($id === null) {
                    throw new MapperParseException("criteria '{$criteriaId}' requires resultMap");
                }
                if ($criteria->getResultMapId() !== $id) {
                    throw new MapperParseException("criteria '{$criteriaId}' must target resultMap '{$id}'");
                }
            }
            if ($projectionId !== null) {
                $projection = $mapper->getProjection($projectionId);
                if ($projection === null) {
                    throw new MapperParseException("Unknown projection id: {$projectionId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException('projection is only allowed for <select>');
                }
                $projectionMapId = $projection->getResultMapId();
                if ($projectionMapId !== null) {
                    if ($id === null) {
                        throw new MapperParseException("projection '{$projectionId}' requires resultMap");
                    }
                    if ($projectionMapId !== $id) {
                        throw new MapperParseException("projection '{$projectionId}' must target resultMap '{$id}'");
                    }
                    if ($statement->getSelectResultType() !== null) {
                        throw new MapperParseException('projection with resultMap cannot be combined with resultType');
                    }
                }
            }
            if ($paginationId !== null) {
                $pagination = $mapper->getPagination($paginationId);
                if ($pagination === null) {
                    throw new MapperParseException("Unknown pagination id: {$paginationId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException('pagination is only allowed for <select>');
                }
                if ($pagination->getMode() === PaginationIr::MODE_KEYSET && !$statement->isDynamic()) {
                    try {
                        SqlHelper::assertKeysetSource($statement->getSql());
                    } catch (\RuntimeException $e) {
                        throw new MapperParseException("Select '{$statement->getId()}': " . $e->getMessage(), 0, $e);
                    }
                }
            }
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                $resultMap = null;
                if ($id !== null) {
                    $resultMap = $mapper->getResultMap($id);
                    if ($resultMap === null) {
                        throw new MapperParseException("Unknown resultMap id: {$id}");
                    }
                } elseif ($statement->getSelectResultType() === null) {
                    throw new MapperParseException(
                        "Select '{$statement->getId()}' requires a resultMap for objects or a resultType for scalar values and rows."
                    );
                }
                if ($resultMap?->hasRelations()) {
                    if ($paginationId !== null && $mapper->hasJoinedCollection($resultMap->getId())) {
                        throw new MapperParseException(
                            "Select '{$statement->getId()}' cannot paginate a joined collection in resultMap '{$resultMap->getId()}'. "
                            . 'Page the owners and load the collection with a separate select.'
                        );
                    }
                    if ($statement->isStream()) {
                        throw new MapperParseException(
                            "stream select does not support relations in resultMap '{$resultMap->getId()}'"
                        );
                    }
                    if ($statement->isReadOnly() || $statement->isNoIdentity()) {
                        throw new MapperParseException(
                            "readOnly/noIdentity select does not support relations in resultMap '{$resultMap->getId()}'"
                        );
                    }
                }
                continue;
            }
            if ($id !== null && $mapper->getResultMap($id) === null) {
                throw new MapperParseException("Unknown resultMap id: {$id}");
            }
        }
        $this->validateResultCacheEvictRegions($mapper);

        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateResultMapCrudLinks($mapper, $resultMap);
            $idColumns = $resultMap->getIdColumns();
            if ($resultMap->hasRelations() && $idColumns === []) {
                throw new MapperParseException(
                    "resultMap '{$resultMap->getId()}' with associations/collections requires at least one <id>"
                );
            }
            if ($resultMap->hasCache() && $idColumns === []) {
                throw new MapperParseException(
                    "resultMap '{$resultMap->getId()}' with cacheUsage requires at least one <id>"
                );
            }

            $this->validateSiblingRelationPrefixes($resultMap);

            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                $this->validateCachedCollectionRelation($mapper, $resultMap, $relation);
                $resultMapId = $relation->getResultMapId();
                if ($resultMapId === null) {
                    if ($relation->isLazy()) {
                        $selectId = $relation->getSelectId();
                        if ($selectId === null) {
                            throw new MapperParseException(
                                "lazy relation '{$relation->getProperty()}' requires select"
                            );
                        }
                        $statement = $mapper->getStatement($selectId);
                        if ($statement === null) {
                            throw new MapperParseException("Unknown select statement: {$selectId}");
                        }
                        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                            throw new MapperParseException("lazy relation '{$relation->getProperty()}' requires select statement");
                        }
                        $selectResultMapId = $statement->getResultMapId();
                        if ($selectResultMapId === null) {
                            throw new MapperParseException(
                                "lazy relation '{$relation->getProperty()}' requires select with resultMap"
                            );
                        }
                        $target = $mapper->getResultMap($selectResultMapId);
                        if ($target === null) {
                            throw new MapperParseException("Unknown resultMap id: {$selectResultMapId}");
                        }
                        if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION && $target->hasDiscriminator()) {
                            throw new MapperParseException(
                                "lazy association '{$relation->getProperty()}' requires a target without a discriminator"
                            );
                        }
                        if ($target->hasRelations()) {
                            throw new MapperParseException(
                                "lazy relation '{$relation->getProperty()}' requires target resultMap '{$selectResultMapId}' without relations"
                            );
                        }
                    }
                    continue;
                }
                $target = $mapper->getResultMap($resultMapId);
                if ($target === null) {
                    throw new MapperParseException("Unknown resultMap id: {$relation->getResultMapId()}");
                }
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $target->getIdColumns() === []) {
                    throw new MapperParseException(
                        "collection '{$relation->getProperty()}' requires target resultMap '{$relation->getResultMapId()}' to have <id>"
                    );
                }
                $prefix = $relation->getColumnPrefix();
                if ($prefix === null && $relation->getSelectId() === null) {
                    $dup = array_intersect(
                        $mapper->resultMapColumns($resultMap),
                        $mapper->resultMapColumns($target)
                    );
                    if ($dup !== []) {
                        throw new MapperParseException(
                            "association/collection '{$relation->getProperty()}' requires columnPrefix to avoid column collisions"
                        );
                    }
                }
            }
        }

        $this->validateRelationDetachLinks($mapper);
        $this->validateRelationLinkStatements($mapper);
        $this->validateOwnedRelationGraph($mapper);
        $this->validateRelationGraph($mapper);
        $this->validateRelationColumnCollisions($mapper);
    }

    private function validateResultCacheEvictRegions(MapperIr $mapper): void
    {
        $knownRegions = array_fill_keys($mapper->queryCacheRegions(), true);

        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                continue;
            }
            foreach ($statement->getResultCacheEvictRegions() as $region) {
                if (isset($knownRegions[$region])) {
                    continue;
                }
                $kind = $statement->getKind();
                $id = $statement->getId();
                throw new MapperParseException(
                    "Unknown cacheEvictRegions region '{$region}' in <{$kind} id=\"{$id}\">"
                );
            }
        }
    }

    private function isNonConcreteType(string $type): bool
    {
        // Default hydration bypasses constructors, including protected and private ones.
        return interface_exists($type) || enum_exists($type)
            || (class_exists($type) && (new \ReflectionClass($type))->isAbstract());
    }

    private function validateDiscriminators(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasDiscriminator()) {
                continue;
            }
            $baseId = $resultMap->getId();
            $baseType = $resultMap->getType();
            $knownBase = class_exists($baseType) || interface_exists($baseType);
            if ($knownBase && $resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE
                && $this->isNonConcreteType($baseType)) {
                throw new MapperParseException("discriminator default=\"base\" requires a concrete class for '{$baseId}'");
            }
            $idProps = $resultMap->getIdProperties();
            if ($idProps === []) {
                throw new MapperParseException(
                    "resultMap '{$baseId}' with discriminator requires at least one <id>"
                );
            }
            $column = $resultMap->getDiscriminatorColumn();
            if ($column !== null) {
                $columns = $mapper->resultMapColumns($resultMap);
                if (!in_array($column, $columns, true)) {
                    throw new MapperParseException(
                        "discriminator column '{$column}' must be mapped in resultMap '{$baseId}'"
                    );
                }
            }
            foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
                $target = $mapper->getResultMap($targetId);
                if ($target === null) {
                    throw new MapperParseException(
                        "discriminator case '{$value}' references unknown resultMap '{$targetId}'"
                    );
                }
                if ($target->hasDiscriminator()) {
                    throw new MapperParseException(
                        "Nested discriminator is not supported: resultMap '{$targetId}'"
                    );
                }
                $targetRoot = $target->getDiscriminatorRootId();
                if ($targetRoot !== null && $targetRoot !== $baseId) {
                    throw new MapperParseException(
                        "resultMap '{$targetId}' is already used by discriminator '{$targetRoot}'"
                    );
                }
                $targetIdProps = $target->getIdProperties();
                if ($targetIdProps !== $idProps) {
                    throw new MapperParseException(
                        "discriminator resultMap '{$targetId}' must use same <id> properties as '{$baseId}'"
                    );
                }
                if ($target->getIdColumns() !== $resultMap->getIdColumns()) {
                    throw new MapperParseException(
                        "discriminator resultMap '{$targetId}' must use the same <id> columns as '{$baseId}'"
                    );
                }
                $targetType = $target->getType();
                if ($this->isNonConcreteType($targetType)) {
                    throw new MapperParseException("discriminator resultMap '{$targetId}' requires a concrete class");
                }
                if ($knownBase && class_exists($targetType) && !is_a($targetType, $baseType, true)) {
                    throw new MapperParseException(
                        "discriminator resultMap '{$targetId}' type '{$targetType}' must extend or implement '{$baseType}'"
                    );
                }
                $target->setDiscriminatorRootId($baseId);
                $target->setIdentityType($baseType);
                // Only the root can declare a primary-key lookup. All its writes share that cache.
                if ($resultMap->hasCache() && !$target->hasCache()) {
                    $target->setCache($resultMap->getCacheUsage(), $resultMap->getCacheRegion());
                }
            }
            $resultMap->setIdentityType($baseType);
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            $resultMap->setIdentityType($resultMap->getIdentityType());
        }
    }

    private function validateEmbeddables(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getEmbeddables() as $embeddable) {
                if ($mapper->getEmbeddableMap($embeddable->getMapId()) === null) {
                    throw new MapperParseException("Unknown embeddableMap id: {$embeddable->getMapId()}");
                }
            }
            $this->validateResultMapEmbeddableColumns($mapper, $resultMap);
        }

        foreach ($mapper->getWriteMaps() as $writeMap) {
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                if ($mapper->getEmbeddableMap($embeddable->getMapId()) === null) {
                    throw new MapperParseException("Unknown embeddableMap id: {$embeddable->getMapId()}");
                }
            }
            $this->validateWriteMapEmbeddableColumns($mapper, $writeMap);
        }
    }

    private function validateResultMapEmbeddableColumns(MapperIr $mapper, ResultMapIr $resultMap): void
    {
        $seen = [];
        foreach ($mapper->resultMapColumns($resultMap) as $column) {
            if (isset($seen[$column])) {
                throw new MapperParseException(
                    "Duplicate column '{$column}' in resultMap '{$resultMap->getId()}'"
                );
            }
            $seen[$column] = true;
        }
    }

    private function validateWriteMapEmbeddableColumns(MapperIr $mapper, WriteMapIr $writeMap): void
    {
        $seen = [];
        foreach ($writeMap->getFields() as $field) {
            $column = $field->getColumn();
            if (isset($seen[$column])) {
                throw new MapperParseException("Duplicate writeMap column '{$column}'");
            }
            $seen[$column] = true;
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($map->getFields() as $field) {
                $column = $prefix . $field->getColumn();
                if (isset($seen[$column])) {
                    throw new MapperParseException("Duplicate writeMap column '{$column}'");
                }
                $seen[$column] = true;
            }
        }
    }

    private function validateResultMapCrudLinks(MapperIr $mapper, ResultMapIr $resultMap): void
    {
        foreach ($resultMap->getInsertIds() as $statementId) {
            $this->validateResultMapCrudLink($mapper, $resultMap, $statementId, StatementIr::KIND_INSERT, 'insert');
        }
        foreach ($resultMap->getUpdateIds() as $statementId) {
            $this->validateResultMapCrudLink($mapper, $resultMap, $statementId, StatementIr::KIND_UPDATE, 'update');
        }
        foreach ($resultMap->getDeleteIds() as $statementId) {
            $this->validateResultMapCrudLink($mapper, $resultMap, $statementId, StatementIr::KIND_DELETE, 'delete');
        }
    }

    private function validateResultMapCrudLink(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ?string $statementId,
        string $kind,
        string $label
    ): void {
        if ($statementId === null) {
            return;
        }
        $statement = $mapper->getStatement($statementId);
        if ($statement === null) {
            throw new MapperParseException(
                "resultMap '{$resultMap->getId()}' {$label} references unknown statement '{$statementId}'"
            );
        }
        if ($statement->getKind() !== $kind) {
            throw new MapperParseException(
                "resultMap '{$resultMap->getId()}' {$label} must reference <{$kind}> statement '{$statementId}'"
            );
        }
    }

    private function validateRelationDetachLinks(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                $detachId = $relation->getDetachId();
                if ($detachId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($detachId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' detach references unknown statement '{$detachId}'"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' detach must reference <update> or <delete> statement '{$detachId}'"
                    );
                }
            }
        }
    }

    private function validateRelationLinkStatements(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                    continue;
                }
                $linkId = $relation->getLinkId();
                if ($linkId === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link is required for ownership=\"link\""
                    );
                }
                $statement = $mapper->getStatement($linkId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link references unknown statement '{$linkId}'"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link must reference <insert> statement '{$linkId}'"
                    );
                }
                if ($mapper->relationTarget($relation) === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link requires a resultMap (directly or via select)"
                    );
                }
                $unlinkId = $relation->getUnlinkId();
                if ($unlinkId !== null) {
                    $unlink = $mapper->getStatement($unlinkId);
                    if ($unlink === null) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlink references unknown statement '{$unlinkId}'"
                        );
                    }
                    $kind = $unlink->getKind();
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlink must reference <update> or <delete> statement '{$unlinkId}'"
                        );
                    }
                }
                $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
                if ($unlinkByOwnerId !== null) {
                    $unlinkByOwner = $mapper->getStatement($unlinkByOwnerId);
                    if ($unlinkByOwner === null) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlinkByOwner references unknown statement '{$unlinkByOwnerId}'"
                        );
                    }
                    $kind = $unlinkByOwner->getKind();
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlinkByOwner must reference <update> or <delete> statement '{$unlinkByOwnerId}'"
                        );
                    }
                }
            }
        }
    }

    private function validateSiblingRelationPrefixes(ResultMapIr $resultMap): void
    {
        $seen = [];
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        foreach ($relations as $relation) {
            if ($relation->getSelectId() !== null) {
                continue;
            }
            $prefix = $relation->getColumnPrefix();
            if ($prefix === null) {
                continue;
            }
            $prev = $seen[$prefix] ?? null;
            if ($prev !== null) {
                throw new MapperParseException(
                    "Duplicate columnPrefix '{$prefix}' for relations '{$prev}' and '{$relation->getProperty()}' in resultMap '{$resultMap->getId()}'"
                );
            }
            $seen[$prefix] = $relation->getProperty();
        }
    }

    private function validateRelationGraph(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateRelationGraphRecursive($mapper, $resultMap, []);
        }
    }

    private function validateOwnedRelationGraph(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateOwnedRelationGraphRecursive($mapper, $resultMap, []);
        }
    }

    /**
     * @param string[] $path
     */
    private function validateRelationGraphRecursive(MapperIr $mapper, ResultMapIr $resultMap, array $path): void
    {
        $id = $resultMap->getId();
        if (in_array($id, $path, true)) {
            $path[] = $id;
            throw new MapperParseException('Cyclic resultMap relation: ' . implode(' -> ', $path));
        }

        $path[] = $id;
        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            $resultMapId = $relation->getResultMapId();
            if ($resultMapId === null || $relation->getSelectId() !== null) {
                continue;
            }
            $target = $mapper->getResultMap($resultMapId);
            if ($target === null) {
                continue;
            }
            $this->validateRelationGraphRecursive($mapper, $target, $path);
        }
    }

    /**
     * @param string[] $path
     */
    private function validateOwnedRelationGraphRecursive(MapperIr $mapper, ResultMapIr $resultMap, array $path): void
    {
        $id = $resultMap->getId();
        if (in_array($id, $path, true)) {
            $path[] = $id;
            throw new MapperParseException('Cyclic owned relation: ' . implode(' -> ', $path));
        }
        $path[] = $id;

        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            foreach ($mapper->relationTargets($relation) as $target) {
                $this->validateOwnedRelationGraphRecursive($mapper, $target, $path);
            }
        }
    }

    private function validateRelationColumnCollisions(MapperIr $mapper): void
    {
        $roots = [];
        foreach ($mapper->getStatements() as $statement) {
            $id = $statement->getResultMapId();
            if ($id === null) {
                continue;
            }
            $root = $mapper->getResultMap($id);
            if ($root !== null) {
                $roots[$id] = $root;
            }
        }

        foreach ($roots as $root) {
            $used = [];
            $this->collectEffectiveColumns($mapper, $root, '', $used, [$root->getId()]);
        }
    }

    /**
     * @param array<string, string> $used
     * @param string[] $path
     */
    private function collectEffectiveColumns(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $prefix,
        array &$used,
        array $path
    ): void {
        foreach ($mapper->resultMapColumns($resultMap) as $column) {
            $effective = $prefix . $column;
            if (isset($used[$effective])) {
                $current = implode(' -> ', $path);
                throw new MapperParseException(
                    "Column collision for '{$effective}' between '{$used[$effective]}' and '{$current}'"
                );
            }
            $used[$effective] = implode(' -> ', $path);
        }

        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            $resultMapId = $relation->getResultMapId();
            if ($resultMapId === null || $relation->getSelectId() !== null) {
                continue;
            }
            $target = $mapper->getResultMap($resultMapId);
            if ($target === null) {
                continue;
            }
            $childPrefix = $prefix . ($relation->getColumnPrefix() ?? '');
            $nextPath = [...$path, $relation->getProperty() . '(' . $target->getId() . ')'];
            $this->collectEffectiveColumns($mapper, $target, $childPrefix, $used, $nextPath);
        }
    }

    private function validateCachedCollectionRelation(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation
    ): void {
        if (!$relation->hasCache()) {
            return;
        }
        $name = $ownerMap->getId() . '.' . $relation->getProperty();
        $single = $relation->getSelectId();
        if ($relation->getKind() !== RelationMapIr::KIND_COLLECTION || $single === null) {
            throw new MapperParseException("Relation '{$name}' cacheUsage requires a collection with select");
        }

        $targetId = null;
        foreach ([$single, $relation->getSelectBatchId()] as $selectId) {
            if ($selectId === null) {
                continue;
            }
            $select = $mapper->getStatement($selectId);
            if ($select === null || $select->getKind() !== StatementIr::KIND_SELECT) {
                // RelationStatementValidator diagnoses missing and non-select statements.
                continue;
            }
            if ($select->getLockMode() !== null) {
                throw new MapperParseException("Cached collection '{$name}' cannot use locking select '{$selectId}'");
            }
            if ($select->isStream()) {
                throw new MapperParseException("Cached collection '{$name}' cannot use streaming select '{$selectId}'");
            }
            if ($select->getResultMapId() === null) {
                throw new MapperParseException("Cached collection '{$name}' requires a select with resultMap");
            }
            $targetId ??= $select->getResultMapId();
            if ($targetId !== $select->getResultMapId()) {
                throw new MapperParseException("Cached collection '{$name}' and batch select '{$selectId}' must use the same resultMap");
            }
        }
        $target = $targetId !== null ? $mapper->getResultMap($targetId) : null;
        if ($target === null) {
            return;
        }
        foreach (array_merge($target->getAssociations(), $target->getCollections()) as $targetRelation) {
            if ($targetRelation->getSelectId() !== null) {
                continue;
            }

            throw new MapperParseException(
                "cached collection relation '{$ownerMap->getId()}.{$relation->getProperty()}' "
                . "requires target resultMap '{$target->getId()}' to use select-based nested relations only"
            );
        }
    }
}
