<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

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

    /**
     * @param array<string, RelationQuery> $queries
     * @param array<string, LazyRelationPlan> $lazy
     */
    public function __construct(
        private readonly MapperIr $mapper,
        private readonly array $queries,
        private readonly array $lazy,
    ) {
        // Secondary loaders can consume the DataAccess rows directly, including by offset.
        $secondary = [];
        foreach ($queries as $query) {
            $secondary[$query->select->getId()] = true;
            if ($query->batchSelect !== null) {
                $secondary[$query->batchSelect->getId()] = true;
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
                    $indexes[ltrim($node->resultMap->getIdentityType(), '\\')][] = $node->id;
                }
            }
            $peers = [];
            foreach ($indexes as $paths) {
                foreach ($paths as $nodeId) {
                    $peers[$nodeId] = array_values(array_diff($paths, [$nodeId]));
                }
            }
            $this->plans[$method] = new RelationPlan($root, $joined, $selects, $deferred, $peers, false, $statement->getClient());
        }
    }

    public function forStatement(StatementIr $statement): ?RelationPlan
    {
        return $this->plans[$statement->getId()] ?? null;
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
        $collectionClass = $relation?->getCollectionClass();
        $backref = $relation?->getBackref();
        $assignAccess = RelationQuery::assignAccess($mapper, $resultMap);

        $currentId = $resultMap->getId();
        if (in_array($currentId, $path, true)) {
            $path[] = $currentId;
            throw new \RuntimeException('Cyclic resultMap relation: ' . implode(' -> ', $path));
        }
        $path[] = $currentId;

        $selectRelations = [];
        $children = [];
        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $childRelation) {
            if ($childRelation->getSelectId() !== null) {
                $key = RelationQuery::key($resultMap, $childRelation);
                $selectRelations[] = new RelationSelect(
                    ++$this->selectRelationIndex, $prefix, $this->queries[$key], $this->lazy[$key] ?? null,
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
            $mapper->resultMapColumns($resultMap),
            $resultMap->getIdColumns(),
            $selectRelations,
            $children,
        );
    }
}
