<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Linking\LinkedStatement;
use Archetype\Codegen\MappingException;

final class MapperValidator
{
    public function validate(LinkedMapping $linked, bool $requireAllMethods = true): void
    {
        $mapper = $linked->mapper;
        foreach ($linked->discriminators as $discriminator) {
            try {
                $this->validateDiscriminator($linked, $discriminator);
            } catch (MappingException $error) {
                throw $error->inDefinition('resultMap', $discriminator->base->getId());
            }
        }
        (new NameCollisionValidator())->validate($mapper, $linked->graph, $linked->symbols, $linked->features);
        $this->validateMapper($linked);
        InterfaceParamValidator::validate($linked);
        (new RelationStatementValidator())->validate($linked);
        $this->validateRelationGraph($linked);
        $this->validateRelationColumnCollisions($linked);
        (new ReturnTypeValidator($linked->dialect))->validate($linked);
        $this->validateLookupScope($linked);
        if ($requireAllMethods) {
            $interface = $mapper->getInterface();
            foreach ($interface->methods ?? [] as $name => $_) {
                if (!isset($linked->statements[$name])) {
                    throw new MappingException(
                        "Interface method has no statement: {$interface->name}::{$name}()",
                        statementId: $name, statementProfile: $mapper->getProfile(),
                    );
                }
            }
        }
    }

    /** Identity keys have no client component. Check again after merging XML and attributes. */
    private function validateLookupScope(LinkedMapping $linked): void
    {
        $types = [];
        $otherClient = false;
        foreach ($linked->statements as $method) {
            $statement = $method->statement;
            $otherClient = $otherClient || $statement->client !== 'default';
            if ($statement->select?->lookup === null || !$linked->lookups[$statement->resultMapId]->reuseIdentity) {
                continue;
            }
            $map = $method->resultMap;
            $type = $map->getIdentityType();
            if (isset($types[$type]) || $map->getDiscriminatorRootId() !== null) {
                throw new MappingException("Only one root primary key lookup is allowed for {$type}");
            }
            $types[$type] = true;
        }
        if ($types !== [] && $otherClient) {
            throw new MappingException('Primary key lookup requires a single default client in the mapper');
        }
    }

    private function validateMapper(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
        $policies = new MapperPolicyValidator();
        $policies->validateConfiguration($mapper);
        $selects = new SelectContractValidator($linked->dialect);
        $selects->validateDefinitions($linked);

        foreach ($linked->resultColumns as $columns) {
            $this->validateColumns($columns);
        }
        foreach ($linked->writeColumns as $id => $columns) {
            $propertyMapId = $columns->map->getPropertyMapId();
            if ($propertyMapId !== null) {
                $properties = $mapper->getPropertyMap($propertyMapId);
                if ($properties === null) {
                    throw (new MappingException("Unknown propertyMap id: {$propertyMapId}"))->inDefinition('writeMap', $id);
                }
                if (ltrim($properties->getType(), '\\') !== $columns->type) {
                    throw (new MappingException(
                        "propertyMap '{$propertyMapId}' must match writeMap '{$id}' type '{$columns->type}'"
                    ))->inDefinition('writeMap', $id);
                }
            }
            $this->validateColumns($columns);
        }

        foreach ($linked->statements as $method) {
            try {
                $policies->validateBindings($method->statement);
                if ($method->writeMap !== null && $mapper->getInterface() === null) {
                    $this->validateGeneratedWriteParam($method);
                }
                if ($method->statement->select !== null) {
                    $selects->validateStatement($linked->features, $method);
                } elseif ($method->statement->insert !== null) {
                    UpsertValidator::validate($method->statement, $linked->dialect);
                }
            } catch (MappingException $error) {
                throw $error->inStatement($method->statement);
            }
        }
        $policies->validateResultCacheEvictRegions($mapper, $linked->features->queryRegions);
        $this->validateResultMaps($linked);
        $policies->validateGraphColumns($linked);
    }

    /** Without a signature, bare names are arguments and a bulk item is not the collection itself. */
    private function validateGeneratedWriteParam(LinkedStatement $method): void
    {
        $statement = $method->statement;
        $write = $statement->write;
        $name = $write->writeParam;
        if ($name === null || !array_any($method->paths, static fn(array $path): bool => $path[0] === $name && $path[1] !== null)) {
            $param = $name === null ? 'writeParam' : "writeParam '{$name}'";
            throw new MappingException(
                "Without an interface, writeMap '{$write->writeMapId}' requires an object path for {$param}. "
                . 'Use writeParam="item" with a path such as #{item.field}.'
            );
        }
        if ($name === $write->bulkParam || isset($statement->inputs->foreachCollections[$name])
            || in_array($name, $statement->inputs->params, true)
            || in_array($name, $statement->insert->selectKey->inputs->params ?? [], true)) {
            throw new MappingException(
                "Object writeParam '{$name}' for writeMap '{$write->writeMapId}' cannot be a collection or scalar SQL binding."
            );
        }
    }

    private function validateResultMaps(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
        $graph = $linked->graph;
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
                if ($relation->hasCache()
                    && ($relation->getKind() !== RelationMapIr::KIND_COLLECTION || $relation->getSelectId() === null)) {
                    $name = $resultMap->getId() . '.' . $relation->getProperty();
                    throw (new MappingException("Relation '{$name}' cacheUsage requires a collection with select"))
                        ->inDefinition('resultMap', $resultMap->getId(), property: $relation->getProperty());
                }
                $resultMapId = $relation->getResultMapId();
                if ($resultMapId === null) {
                    continue;
                }
                $target = $mapper->getResultMap($resultMapId);
                if ($target === null) {
                    throw (new MappingException("Unknown resultMap id: {$resultMapId}"))
                        ->inDefinition('resultMap', $resultMap->getId(), property: $relation->getProperty());
                }
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $target->getIdColumns() === []) {
                    throw new MappingException(
                        "collection '{$relation->getProperty()}' requires target resultMap '{$relation->getResultMapId()}' to have <id>"
                    );
                }
                $prefix = $relation->getColumnPrefix();
                if ($prefix === null && $relation->getSelectId() === null) {
                    $dup = array_intersect_key(
                        $linked->resultColumns[$resultMap->getId()]->properties,
                        $linked->resultColumns[$resultMapId]->properties,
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
        $this->validateRelationLinkStatements($mapper, $graph);
        $this->validateOwnedRelationGraph($mapper, $graph);
    }

    private function isNonConcreteType(string $type): bool
    {
        // Default hydration bypasses constructors, including protected and private ones.
        return interface_exists($type) || enum_exists($type)
            || (class_exists($type) && (new \ReflectionClass($type))->isAbstract());
    }

    private function validateDiscriminator(LinkedMapping $linked, Discriminator $discriminator): void
    {
        $resultMap = $discriminator->base;
        $baseId = $resultMap->getId();
        $baseType = $resultMap->getType();
        $knownBase = class_exists($baseType) || interface_exists($baseType);
        if ($knownBase && $discriminator->useBase && $this->isNonConcreteType($baseType)) {
            throw new MappingException("discriminator default=\"base\" requires a concrete class for '{$baseId}'");
        }
        $idProps = $resultMap->getIdProperties();
        if ($idProps === []) {
            throw new MappingException(
                "resultMap '{$baseId}' with discriminator requires at least one <id>"
            );
        }
        $column = $discriminator->column;
        if (!isset($linked->resultColumns[$baseId]->properties[$column])) {
            throw new MappingException(
                "discriminator column '{$column}' must be mapped in resultMap '{$baseId}'"
            );
        }
        foreach ($discriminator->targets as $targetId => $target) {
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
        }
    }

    /** @param MapColumns<ResultMapIr>|MapColumns<WriteMapIr> $columns */
    private function validateColumns(MapColumns $columns): void
    {
        if (count($columns->properties) !== count($columns->byPath)) {
            $seen = [];
            foreach ($columns->byPath as $path => $name) {
                if (isset($seen[$name])) {
                    $id = $columns->map->getId();
                    $write = $columns->map instanceof WriteMapIr;
                    $property = $columns->root($path);
                    $context = $write ? "Duplicate writeMap column '{$name}'" : "Duplicate column '{$name}' in resultMap '{$id}'";
                    throw (new MappingException("{$context} ({$id}.{$path})"))
                        ->inDefinition($write ? 'writeMap' : 'resultMap', $id, property: $property);
                }
                $seen[$name] = true;
            }
        }
        foreach ($columns->policyPaths as $name => $paths) {
            if (isset($paths[1])) {
                $id = $columns->map->getId();
                $kind = $columns->map instanceof WriteMapIr ? 'writeMap' : 'resultMap';
                throw (new MappingException(
                    "Duplicate policy column '{$name}' in {$kind} '{$id}' for '{$paths[0]}' and '{$paths[1]}'"
                ))->inDefinition($kind, $id, property: $columns->root($paths[1]));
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
        if ($statement->kind !== $kind) {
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
                $kind = $statement->kind;
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' detach must reference <update> or <delete> statement '{$detachId}'"
                    );
                }
            }
        }
    }

    private function validateRelationLinkStatements(MapperIr $mapper, WriteGraph $graph): void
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
                if ($statement->kind !== StatementIr::KIND_INSERT) {
                    throw new MappingException(
                        "relation '{$relation->getProperty()}' link must reference <insert> statement '{$linkId}'"
                    );
                }
                if ($graph->targets($resultMap, $relation) === []) {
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
                    $kind = $unlink->kind;
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MappingException(
                            "relation '{$relation->getProperty()}' unlink must reference <update> or <delete> statement '{$unlinkId}'"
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

    private function validateRelationGraph(LinkedMapping $linked): void
    {
        $active = $done = [];
        foreach ($linked->features->relationMaps as $id => $_) {
            $this->checkReadPath($linked, $id, $active, $done);
        }
    }

    private function validateOwnedRelationGraph(MapperIr $mapper, WriteGraph $graph): void
    {
        $active = $done = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->checkOwnedPath($graph, $resultMap, $active, $done);
        }
    }

    /** @return \Generator<int, array{RelationMapIr, ResultMapIr}> */
    private function joinedRelations(MapperIr $mapper, ResultMapIr $map): \Generator
    {
        foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
            $id = $relation->getJoinedResultMapId();
            if ($id !== null) {
                // Explicit references were checked before either graph traversal.
                yield [$relation, $mapper->getResultMap($id) ?? throw new \LogicException("Missing joined map '{$id}'")];
            }
        }
    }

    /**
     * Every invocation for a map expands the same relations, even when L1 returns an existing instance.
     * Removing explicitly bounded transitions must leave a DAG. Check their targets as roots too.
     * @param array<string, string> $active Map ID to the outgoing step on this path.
     * @param array<string, true> $done
     */
    private function checkReadPath(LinkedMapping $linked, string $id, array &$active, array &$done): void
    {
        if (isset($done[$id])) {
            return;
        }
        foreach ($linked->readRelations($id) as [$owner, $relation, $query]) {
            $target = $query === null ? $relation->getJoinedResultMapId() : $query->eagerMapId;
            if ($target === null || isset($done[$target]) || ($query !== null && $relation->getMaxDepth() !== null)) {
                continue;
            }
            $load = $query === null ? 'JOIN' : ($query->batchSelect === null ? 'select ' : 'batch ') . $query->source->id;
            $case = $id === $owner->getId() ? '' : "{$id} case ";
            $active[$id] = "{$case}{$owner->getId()}.{$relation->getProperty()} [{$load}]";
            if (isset($active[$target])) {
                $path = implode(' -> ', [...$active, $target]);
                throw (new MappingException(
                    "Cyclic resultMap relation: {$path}. Use backref for an existing owner or bound a recursive select with maxDepth."
                ))->inDefinition('resultMap', $owner->getId(), property: $relation->getProperty());
            }
            $this->checkReadPath($linked, $target, $active, $done);
            unset($active[$id]);
        }
        $done[$id] = true;
    }

    /**
     * Ownership follows write targets, including discriminator cases, regardless of read boundaries.
     * @param array<string, true> $active
     * @param array<string, true> $done
     */
    private function checkOwnedPath(WriteGraph $graph, ResultMapIr $resultMap, array &$active, array &$done): void
    {
        $id = $resultMap->getId();
        if (isset($done[$id])) {
            return;
        }
        $active[$id] = true;
        foreach ([...$resultMap->getAssociations(), ...$resultMap->getCollections()] as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            foreach ($graph->targets($resultMap, $relation) as $target) {
                if (isset($active[$target->getId()])) {
                    $path = implode(' -> ', [...array_keys($active), $target->getId()]);
                    throw (new MappingException("Cyclic owned relation: {$path}"))
                        ->inDefinition('resultMap', $id, property: $relation->getProperty());
                }
                $this->checkOwnedPath($graph, $target, $active, $done);
            }
        }
        unset($active[$id]);
        $done[$id] = true;
    }

    private function validateRelationColumnCollisions(LinkedMapping $linked): void
    {
        $roots = [];
        foreach ($linked->statements as $statement) {
            if ($statement->resultMap !== null) {
                $roots[$statement->resultMap->getId()] = $statement->resultMap;
            }
        }

        foreach ($roots as $root) {
            $used = [];
            $this->collectEffectiveColumns($linked, $root, '', $used, [$root->getId()]);
        }
    }

    /**
     * @param array<string, string> $used
     * @param string[] $path
     */
    private function collectEffectiveColumns(
        LinkedMapping $linked,
        ResultMapIr $resultMap,
        string $prefix,
        array &$used,
        array $path
    ): void {
        foreach ($linked->resultColumns[$resultMap->getId()]->properties as $column => $_) {
            $effective = $prefix . $column;
            if (isset($used[$effective])) {
                $current = implode(' -> ', $path);
                throw new MappingException(
                    "Column collision for '{$effective}' between '{$used[$effective]}' and '{$current}'"
                );
            }
            $used[$effective] = implode(' -> ', $path);
        }

        foreach ($this->joinedRelations($linked->mapper, $resultMap) as [$relation, $target]) {
            $childPrefix = $prefix . ($relation->getColumnPrefix() ?? '');
            $nextPath = [...$path, $relation->getProperty() . '(' . $target->getId() . ')'];
            $this->collectEffectiveColumns($linked, $target, $childPrefix, $used, $nextPath);
        }
    }
}
