<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class RelationTreeBuilder
{
    private int $relationNodeIndex = 0;
    private int $selectRelationIndex = 0;

    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    public function buildRelationTree(MapperIr $mapper, ResultMapIr $resultMap): RelationNode
    {
        $this->relationNodeIndex = 0;
        $this->selectRelationIndex = 0;
        return $this->buildRelationNode($mapper, $resultMap, '', [], null);
    }

    /**
     * @return RelationNode[]
     */
    public function collectRelationNodes(RelationNode $node): array
    {
        $out = [];
        $this->collectRelationNodesRecursive($node, $out);
        return $out;
    }

    /**
     * @return RelationSelect[]
     */
    public function collectSelectRelations(RelationNode $node): array
    {
        $out = [];
        $this->collectSelectRelationsRecursive($node, $out);
        return $out;
    }

    /**
     * @param string[] $path
     */
    private function buildRelationNode(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $prefix,
        array $path,
        ?RelationMapIr $relation
    ): RelationNode {
        $id = $relation === null ? 0 : ++$this->relationNodeIndex;
        $kind = $relation?->getKind();
        $property = $relation?->getProperty();
        $indexVar = null;
        $bucketVar = null;
        $collectionClass = $relation?->getCollectionClass();
        $backref = $relation?->getBackref();
        $assignAccess = $this->resolveAssignAccess($mapper, $resultMap);

        if ($relation !== null) {
            $indexVar = '$relIndex' . $id;
            $bucketBase = $relation->getKind() === RelationMapIr::KIND_ASSOCIATION
                ? '$assocBuckets'
                : '$collectionBuckets';
            $bucketVar = $bucketBase . $id;
        }

        $currentId = $resultMap->getId();
        if (in_array($currentId, $path, true)) {
            $path[] = $currentId;
            throw new \RuntimeException('Cyclic resultMap relation: ' . implode(' -> ', $path));
        }
        $path[] = $currentId;

        $selectRelations = [];
        $children = [];
        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $childRelation) {
            $selectId = $childRelation->getSelectId();
            if ($selectId !== null) {
                $selectBatch = $childRelation->isSelectBatch();
                $batchSelectId = $selectBatch ? ($childRelation->getSelectBatchId() ?? $selectId) : null;
                $batchParam = $childRelation->getBatchParam();
                $keyProperty = null;
                $keyProperties = null;
                $paramMap = $childRelation->getSelectParamMap();
                $paramOrder = null;
                if ($paramMap !== null) {
                    $paramOrder = $this->resolveSelectRelationParamOrder($mapper, $selectId, $paramMap);
                }
                if ($selectBatch) {
                    if ($batchSelectId === null) {
                        throw new \RuntimeException("Missing batch select id for relation '{$childRelation->getProperty()}'");
                    }
                    if ($paramMap !== null) {
                        $keyProperties = $this->resolveSelectRelationKeyProperties($mapper, $batchSelectId, $paramMap);
                    } else {
                        $column = $childRelation->getSelectColumn();
                        if ($column === null) {
                            throw new \RuntimeException("Missing select column for relation '{$childRelation->getProperty()}'");
                        }
                        $keyProperty = $this->resolveSelectRelationKeyProperty($mapper, $batchSelectId, $column);
                    }
                }
                $parentAssignAccess = $assignAccess;
                $backrefAssignAccess = null;
                if ($childRelation->getBackref() !== null) {
                    $backrefAssignAccess = $this->resolveSelectTargetAssignAccess($mapper, $selectId);
                }
                $selectRelations[] = new RelationSelect(
                    ++$this->selectRelationIndex,
                    $childRelation->getKind(),
                    $childRelation->getProperty(),
                    $resultMap->getType(),
                    $parentAssignAccess,
                    $selectId,
                    $batchSelectId,
                    $batchParam,
                    $childRelation->getSelectColumn(),
                    $prefix,
                    $selectBatch,
                    $childRelation->getCollectionClass(),
                    $childRelation->getBackref(),
                    $backrefAssignAccess,
                    $childRelation->isLazy(),
                    $childRelation->isLazy()
                        ? $this->context->lazyClassName($resultMap->getType(), $childRelation->getProperty())
                        : null,
                    $this->context->lazyLoaderMethod($childRelation->getProperty()),
                    $keyProperty,
                    $keyProperties,
                    $paramMap,
                    $paramOrder,
                    $childRelation->getBatchChunk(),
                    $childRelation->getCacheUsage(),
                    $childRelation->getCacheRegion()
                );
                continue;
            }
            $resultMapId = $childRelation->getResultMapId();
            if ($resultMapId === null) {
                continue;
            }
            $target = $mapper->getResultMap($resultMapId);
            if ($target === null) {
                throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
            }
            $childPrefix = $prefix . ($childRelation->getColumnPrefix() ?? '');
            $children[] = $this->buildRelationNode($mapper, $target, $childPrefix, $path, $childRelation);
        }

        return new RelationNode(
            $id,
            $kind,
            $property,
            $collectionClass,
            $backref,
            $assignAccess,
            $resultMap,
            $prefix,
            $this->context->buildMethodName($resultMap),
            $this->resultMapColumns($resultMap),
            $this->resultMapIdColumns($resultMap),
            $selectRelations,
            $children,
            $indexVar,
            $bucketVar
        );
    }

    private function resolveAssignAccess(MapperIr $mapper, ResultMapIr $resultMap): ?string
    {
        $assign = $resultMap->getAssignAccess() ?? $mapper->getAssignAccess();
        if ($assign === 'mixed') {
            return null;
        }
        return $assign;
    }

    private function resolveSelectTargetAssignAccess(MapperIr $mapper, string $selectId): ?string
    {
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return $mapper->getAssignAccess();
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return $mapper->getAssignAccess();
        }
        $target = $mapper->getResultMap($resultMapId);
        if ($target === null) {
            return $mapper->getAssignAccess();
        }
        return $this->resolveAssignAccess($mapper, $target);
    }

    /**
     * @param RelationNode[] $out
     */
    private function collectRelationNodesRecursive(RelationNode $node, array &$out): void
    {
        foreach ($node->children as $child) {
            $out[] = $child;
            $this->collectRelationNodesRecursive($child, $out);
        }
    }

    /**
     * @param RelationSelect[] $out
     */
    private function collectSelectRelationsRecursive(RelationNode $node, array &$out): void
    {
        foreach ($node->selectRelations as $relation) {
            $out[] = $relation;
        }
        foreach ($node->children as $child) {
            $this->collectSelectRelationsRecursive($child, $out);
        }
    }

    private function resolveSelectRelationKeyProperty(MapperIr $mapper, string $selectId, string $column): string
    {
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown select statement: {$selectId}");
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new \RuntimeException("Relation select '{$selectId}' requires resultMap for batch mapping");
        }
        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
        }
        foreach ($resultMap->getFields() as $field) {
            if ($field->getColumn() === $column) {
                return $field->getProperty();
            }
        }
        throw new \RuntimeException(
            "Relation select '{$selectId}' missing column '{$column}' in resultMap '{$resultMapId}'"
        );
    }

    /**
     * @param array<string, string> $paramMap
     * @return array<string, string>
     */
    private function resolveSelectRelationKeyProperties(MapperIr $mapper, string $selectId, array $paramMap): array
    {
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown select statement: {$selectId}");
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new \RuntimeException("Relation select '{$selectId}' requires resultMap for batch mapping");
        }
        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
        }
        $columnMap = [];
        foreach ($resultMap->getFields() as $field) {
            $columnMap[$field->getColumn()] = $field->getProperty();
        }
        $properties = [];
        foreach ($paramMap as $param => $column) {
            $property = $columnMap[$column] ?? null;
            if ($property === null) {
                throw new \RuntimeException(
                    "Relation select '{$selectId}' missing column '{$column}' in resultMap '{$resultMapId}'"
                );
            }
            $properties[$param] = $property;
        }
        return $properties;
    }

    /**
     * @param array<string, string> $paramMap
     * @return string[]
     */
    private function resolveSelectRelationParamOrder(MapperIr $mapper, string $selectId, array $paramMap): array
    {
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown select statement: {$selectId}");
        }
        $order = $this->context->orderedParams($statement);
        $ordered = [];
        foreach ($order as $name) {
            if (array_key_exists($name, $paramMap)) {
                $ordered[] = $name;
            }
        }
        if (count($ordered) !== count($paramMap)) {
            throw new \RuntimeException("Relation select '{$selectId}' parameter mapping is incomplete");
        }
        return $ordered;
    }

    /**
     * @return string[]
     */
    private function resultMapColumns(ResultMapIr $resultMap): array
    {
        $columns = [];
        foreach ($resultMap->getFields() as $field) {
            $columns[] = $field->getColumn();
        }
        return $columns;
    }

    /**
     * @return string[]
     */
    private function resultMapIdColumns(ResultMapIr $resultMap): array
    {
        $columns = [];
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $columns[] = $field->getColumn();
            }
        }
        return $columns;
    }
}
