<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class RelationPlanner
{
    private int $relationNodeIndex = 0;
    private int $selectRelationIndex = 0;
    /** @var array<string, RelationNode> */
    private array $roots = [];
    /** @var array<string, RelationPlan> */
    private array $plans = [];

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MapperIr $mapper,
    ) {
        // Secondary loaders can consume the DataAccess rows directly, including by offset.
        $secondary = [];
        foreach ($mapper->getResultMaps() as $map) {
            foreach (array_merge($map->getAssociations(), $map->getCollections()) as $relation) {
                if ($relation->getSelectId() !== null) {
                    $secondary[$relation->getSelectId()] = true;
                }
                if ($relation->getSelectBatchId() !== null) {
                    $secondary[$relation->getSelectBatchId()] = true;
                }
            }
        }

        foreach ($mapper->getStatements() as $statement) {
            $id = $statement->getResultMapId();
            if ($statement->getKind() !== StatementIr::KIND_SELECT || $id === null || $statement->getReturnType() === 'void') {
                continue;
            }
            $map = $mapper->getResultMap($id);
            if (!$map?->hasRelations()) {
                continue;
            }
            $root = $this->root($map);
            $joined = $selects = [];
            $this->collect($root, $joined, $selects);
            $method = $statement->getId();
            // Finish fetching all locked rows before refreshing any managed instance.
            $refresh = $statement->getLockMode() !== null;
            if ($refresh || $joined === [] || $selects !== [] || $statement->getResultCacheTtl() !== null || isset($secondary[$method])) {
                $this->plans[$method] = new RelationPlan($root, $joined, $selects, [], [], $refresh, $statement->getClient());
                continue;
            }

            // Until the final fetch, paths of the same type share objects through their local indexes.
            $deferred = [];
            $indexes = [];
            foreach ([$root, ...$joined] as $node) {
                if ($node->idColumns !== []) {
                    $deferred[] = $node;
                    $indexes[$this->context->identityTypeLiteral($node->resultMap)][$node->id] = $node->indexVar;
                }
            }
            $peers = [];
            foreach ($indexes as $paths) {
                foreach ($paths as $nodeId => $index) {
                    $peers[$nodeId] = array_values(array_diff($paths, [$index]));
                }
            }
            $this->plans[$method] = new RelationPlan($root, $joined, $selects, $deferred, $peers, false, $statement->getClient());
        }
    }

    public function forStatement(StatementIr $statement): ?RelationPlan
    {
        return $this->plans[$statement->getId()] ?? null;
    }

    /** Joined graphs resolve the transaction in their own result-set hydrator. */
    public function needsRowTransaction(StatementIr $statement): bool
    {
        return $this->forStatement($statement) === null && $this->mapper->tracksIdentity($statement);
    }

    private function root(ResultMapIr $resultMap): RelationNode
    {
        $this->relationNodeIndex = 0;
        $this->selectRelationIndex = 0;
        return $this->roots[$resultMap->getId()] ??= $this->buildRelationNode($this->mapper, $resultMap, '', [], null);
    }

    /**
     * @param list<RelationNode> $joined
     * @param list<RelationSelect> $selects
     */
    private function collect(RelationNode $node, array &$joined, array &$selects): void
    {
        foreach ($node->selectRelations as $select) {
            $selects[] = $select;
        }
        foreach ($node->children as $child) {
            $joined[] = $child;
            $this->collect($child, $joined, $selects);
        }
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
        $indexVar = '$index';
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
                $statement = $mapper->getStatement($selectId)
                    ?? throw new \LogicException("Missing relation select '{$selectId}'");
                $batch = null;
                if ($childRelation->isSelectBatch()) {
                    $batchId = $childRelation->getSelectBatchId() ?? $selectId;
                    $batch = $mapper->getStatement($batchId) ?? throw new \LogicException("Missing batch select '{$batchId}'");
                }
                $columns = $childRelation->selectColumns($statement);
                $argumentTypes = [];
                $method = $this->context->getInterfaceMethod($mapper, $selectId);
                foreach ($method?->getParameters() ?? [] as $parameter) {
                    $type = $parameter->getType();
                    if ($type instanceof \ReflectionNamedType && in_array($type->getName(), ['int', 'string'], true)) {
                        $argumentTypes[$parameter->getName()] = $type->getName();
                    }
                }
                $parentAssignAccess = $assignAccess;
                $backrefAssignAccess = null;
                if ($childRelation->getBackref() !== null) {
                    $backrefAssignAccess = $this->resolveSelectTargetAssignAccess($mapper, $batch ?? $statement);
                }
                $selectRelations[] = new RelationSelect(
                    ++$this->selectRelationIndex,
                    $childRelation->getKind(),
                    $childRelation->getProperty(),
                    $parentAssignAccess,
                    $statement,
                    $batch,
                    $prefix,
                    $childRelation->getCollectionClass(),
                    $childRelation->getBackref(),
                    $backrefAssignAccess,
                    $childRelation->isLazy()
                        ? $this->context->lazyClassName($resultMap->getType(), $childRelation->getProperty())
                        : null,
                    $columns,
                    $argumentTypes,
                    $childRelation->getBatchChunk(),
                    $childRelation->hasCache() ? $childRelation->relationId($resultMap->getType()) : null,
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
            $mapper->resultMapColumns($resultMap),
            $resultMap->getIdColumns(),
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

    private function resolveSelectTargetAssignAccess(MapperIr $mapper, StatementIr $statement): ?string
    {
        $id = $statement->getResultMapId();
        $target = $id !== null ? $mapper->getResultMap($id) : null;
        return $target === null ? $mapper->getAssignAccess() : $this->resolveAssignAccess($mapper, $target);
    }
}
