<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Planning\WriteGraphPlan;
use Archetype\Database\SqlDialect;

final class MapperValidator
{
    public function __construct(private readonly ?SqlDialect $dialect = null) {}

    /**
     * @param list<array{StatementIr,string}> $lookups
     */
    public function validate(MapperIr $mapper, array $lookups = [], bool $complete = false): LinkedMapping
    {
        $this->validateDiscriminators($mapper);
        $parser = new PrimaryKeyLookupParser();
        foreach ($lookups as [$statement, $lookup]) {
            if ($mapper->getStatement($statement->getId()) === $statement) {
                $parser->parse($mapper, $statement, $lookup);
            }
        }
        InterfaceParamValidator::bindSignatures($mapper);

        $features = new MapperFeatures($mapper);
        $graph = new WriteGraphPlan($mapper, $features->lookupWriteTargets);
        $symbols = new MapperSymbols($mapper, $graph->enabled, $features);
        (new NameCollisionValidator())->validate($mapper, $graph, $symbols, $features);
        $this->validateMapper($mapper, $features);
        $bindings = InterfaceParamValidator::validate($mapper, $complete);
        $queries = (new RelationStatementValidator())->validate($mapper);
        (new ReturnTypeValidator($this->dialect))->validate($mapper);
        $parser->validateScope($mapper);
        if ($complete) {
            $mapper->repositoryStatements();
            $mapper->seal();
        }
        return new LinkedMapping($features, $symbols, $graph, $bindings, $queries);
    }

    private function validateMapper(MapperIr $mapper, MapperFeatures $features): void
    {
        $policies = new MapperPolicyValidator();
        $policies->validateConfiguration($mapper);
        $selects = new SelectContractValidator($this->dialect);
        $selects->validateDefinitions($mapper);

        foreach ($mapper->getWriteMaps() as $writeMap) {
            $propertyMapId = $writeMap->getPropertyMapId();
            if ($propertyMapId !== null && $mapper->getPropertyMap($propertyMapId) === null) {
                throw new MappingException("Unknown propertyMap id: {$propertyMapId}");
            }
        }

        $this->validateEmbeddables($mapper);

        foreach ($mapper->getStatements() as $statement) {
            $writeMapId = $statement->getWriteMapId();
            if ($writeMapId !== null && $mapper->getWriteMap($writeMapId) === null) {
                throw new MappingException("Unknown writeMap id: {$writeMapId}");
            }
            $policies->validateBindings($statement);
            $selects->validateStatement($mapper, $statement);
            $id = $statement->getResultMapId();
            if ($statement->getKind() !== StatementIr::KIND_SELECT && $id !== null && $mapper->getResultMap($id) === null) {
                throw new MappingException("Unknown resultMap id: {$id}");
            }
        }
        $policies->validateResultCacheEvictRegions($mapper, $features->queryRegions);
        $this->validateResultMaps($mapper);
    }

    private function validateResultMaps(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateResultMapCrudLinks($mapper, $resultMap);
            $idColumns = $resultMap->getIdColumns();
            if ($resultMap->hasRelations() && $idColumns === []) {
                throw new MappingException(
                    "resultMap '{$resultMap->getId()}' with associations/collections requires at least one <id>"
                );
            }
            if ($resultMap->hasCache() && $idColumns === []) {
                throw new MappingException(
                    "resultMap '{$resultMap->getId()}' with cacheUsage requires at least one <id>"
                );
            }

            $this->validateSiblingRelationPrefixes($resultMap);

            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                $this->validateCachedCollectionRelation($mapper, $resultMap, $relation);
                $resultMapId = $relation->getResultMapId();
                if ($resultMapId === null) {
                    continue;
                }
                $target = $mapper->getResultMap($resultMapId);
                if ($target === null) {
                    throw new MappingException("Unknown resultMap id: {$relation->getResultMapId()}");
                }
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $target->getIdColumns() === []) {
                    throw new MappingException(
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
                        throw new MappingException(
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
                throw new MappingException("discriminator default=\"base\" requires a concrete class for '{$baseId}'");
            }
            $idProps = $resultMap->getIdProperties();
            if ($idProps === []) {
                throw new MappingException(
                    "resultMap '{$baseId}' with discriminator requires at least one <id>"
                );
            }
            $column = $resultMap->getDiscriminatorColumn();
            if ($column !== null) {
                $columns = $mapper->resultMapColumns($resultMap);
                if (!in_array($column, $columns, true)) {
                    throw new MappingException(
                        "discriminator column '{$column}' must be mapped in resultMap '{$baseId}'"
                    );
                }
            }
            foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
                $target = $mapper->getResultMap($targetId);
                if ($target === null) {
                    throw new MappingException(
                        "discriminator case '{$value}' references unknown resultMap '{$targetId}'"
                    );
                }
                if ($target->hasDiscriminator()) {
                    throw new MappingException(
                        "Nested discriminator is not supported: resultMap '{$targetId}'"
                    );
                }
                $targetRoot = $target->getDiscriminatorRootId();
                if ($targetRoot !== null && $targetRoot !== $baseId) {
                    throw new MappingException(
                        "resultMap '{$targetId}' is already used by discriminator '{$targetRoot}'"
                    );
                }
                $targetIdProps = $target->getIdProperties();
                if ($targetIdProps !== $idProps) {
                    throw new MappingException(
                        "discriminator resultMap '{$targetId}' must use same <id> properties as '{$baseId}'"
                    );
                }
                if ($target->getIdColumns() !== $resultMap->getIdColumns()) {
                    throw new MappingException(
                        "discriminator resultMap '{$targetId}' must use the same <id> columns as '{$baseId}'"
                    );
                }
                $targetType = $target->getType();
                if ($this->isNonConcreteType($targetType)) {
                    throw new MappingException("discriminator resultMap '{$targetId}' requires a concrete class");
                }
                if ($knownBase && class_exists($targetType) && !is_a($targetType, $baseType, true)) {
                    throw new MappingException(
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
                    throw new MappingException("Unknown embeddableMap id: {$embeddable->getMapId()}");
                }
            }
            $this->validateResultMapEmbeddableColumns($mapper, $resultMap);
        }

        foreach ($mapper->getWriteMaps() as $writeMap) {
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                if ($mapper->getEmbeddableMap($embeddable->getMapId()) === null) {
                    throw new MappingException("Unknown embeddableMap id: {$embeddable->getMapId()}");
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
                throw new MappingException(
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
                throw new MappingException("Duplicate writeMap column '{$column}'");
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
                    throw new MappingException("Duplicate writeMap column '{$column}'");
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
            throw new MappingException(
                "resultMap '{$resultMap->getId()}' {$label} references unknown statement '{$statementId}'"
            );
        }
        if ($statement->getKind() !== $kind) {
            throw new MappingException(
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
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' detach references unknown statement '{$detachId}'"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MappingException(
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
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' link is required for ownership=\"link\""
                    );
                }
                $statement = $mapper->getStatement($linkId);
                if ($statement === null) {
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' link references unknown statement '{$linkId}'"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' link must reference <insert> statement '{$linkId}'"
                    );
                }
                if ($mapper->relationTarget($relation) === null) {
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' link requires a resultMap (directly or via select)"
                    );
                }
                $unlinkId = $relation->getUnlinkId();
                if ($unlinkId !== null) {
                    $unlink = $mapper->getStatement($unlinkId);
                    if ($unlink === null) {
                        throw new MappingException(
                            "relation '{$relation->getProperty()}' unlink references unknown statement '{$unlinkId}'"
                        );
                    }
                    $kind = $unlink->getKind();
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MappingException(
                            "relation '{$relation->getProperty()}' unlink must reference <update> or <delete> statement '{$unlinkId}'"
                        );
                    }
                }
                $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
                if ($unlinkByOwnerId !== null) {
                    $unlinkByOwner = $mapper->getStatement($unlinkByOwnerId);
                    if ($unlinkByOwner === null) {
                        throw new MappingException(
                            "relation '{$relation->getProperty()}' unlinkByOwner references unknown statement '{$unlinkByOwnerId}'"
                        );
                    }
                    $kind = $unlinkByOwner->getKind();
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MappingException(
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
                throw new MappingException(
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
            throw new MappingException('Cyclic resultMap relation: ' . implode(' -> ', $path));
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
            throw new MappingException('Cyclic owned relation: ' . implode(' -> ', $path));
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
                throw new MappingException(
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
            throw new MappingException("Relation '{$name}' cacheUsage requires a collection with select");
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
                throw new MappingException("Cached collection '{$name}' cannot use locking select '{$selectId}'");
            }
            if ($select->isStream()) {
                throw new MappingException("Cached collection '{$name}' cannot use streaming select '{$selectId}'");
            }
            if ($select->getResultMapId() === null) {
                throw new MappingException("Cached collection '{$name}' requires a select with resultMap");
            }
            $targetId ??= $select->getResultMapId();
            if ($targetId !== $select->getResultMapId()) {
                throw new MappingException("Cached collection '{$name}' and batch select '{$selectId}' must use the same resultMap");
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

            throw new MappingException(
                "cached collection relation '{$ownerMap->getId()}.{$relation->getProperty()}' "
                . "requires target resultMap '{$target->getId()}' to use select-based nested relations only"
            );
        }
    }
}
