<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Linking\LinkedStatement;

final class RelationPlanner
{
    private int $relationNodeIndex = 0;
    private int $selectRelationIndex = 0;
    /** @var array<string, RelationNode> */
    private array $roots = [];
    /** @var array<string, true> */
    private readonly array $secondary;
    /** @var array<string, DirectSelectPlan|BatchSelectPlan|LazyRelationPlan> */
    private array $loads;
    /** @var array<string, array<string, PropertyAssignment>> */
    private array $assignments = [];
    /** @var array<string, LazyRelationPlan> Includes owners without a root SELECT. */
    public readonly array $lazy;

    public function __construct(private readonly LinkedMapping $mapping)
    {
        // Secondary loaders can consume the DataAccess rows directly, including by offset.
        $secondary = $lazy = [];
        foreach ($mapping->queries as $key => $query) {
            $secondary[$query->select->id] = true;
            if ($query->batchSelect !== null) {
                $secondary[$query->batchSelect->id] = true;
            }
            if ($query->relation->isLazy()) {
                $backref = $this->backref($query->parent, $query->relation, $query->target);
                $lazy[$key] = LazyRelationPlanner::plan($query, $backref);
            }
        }
        $this->secondary = $secondary;
        $this->loads = $lazy;
        $this->lazy = $lazy;
    }

    public function forStatement(LinkedStatement $linked): ?RelationPlan
    {
        $statement = $linked->statement;
        $map = $linked->resultMap;
        if ($map === null || !isset($this->mapping->features->relationMaps[$map->getId()])) {
            return null;
        }
        $root = $this->root($map);
        $joined = $selects = [];
        $this->collect($root, $joined, $selects);
        $method = $statement->id;
        // Finish fetching all locked rows before refreshing any managed instance.
        $refresh = $statement->select?->lockMode !== null;
        if ($refresh || $joined === [] || $selects !== [] || $statement->select?->resultCacheTtl !== null || isset($this->secondary[$method])) {
            return new RelationPlan($root, $joined, $selects, [], [], $refresh, $statement->client);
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
        return new RelationPlan($root, $joined, $selects, $deferred, $peers, false, $statement->client);
    }

    private function root(ResultMapIr $resultMap): RelationNode
    {
        $this->relationNodeIndex = 0;
        $this->selectRelationIndex = 0;
        return $this->roots[$resultMap->getId()] ??= $this->buildRelationNode($resultMap, '', [], null);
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
        ResultMapIr $resultMap,
        string $prefix,
        array $path,
        ?RelationMapIr $relation,
        ?ResultMapIr $parent = null,
        ?string $ownerType = null,
    ): RelationNode {
        $id = $relation === null ? 0 : ++$this->relationNodeIndex;
        $kind = $relation?->getKind();
        $assignment = $backref = $collection = null;
        if ($relation !== null && $parent !== null) {
            $assignment = $this->assignment($parent, $relation);
            $backref = $this->backref($parent, $relation, $resultMap);
            $collection = CollectionPlan::forRelation($parent, $relation);
        }

        $currentId = $resultMap->getId();
        if (in_array($currentId, $path, true)) {
            $path[] = $currentId;
            throw new \RuntimeException('Cyclic resultMap relation: ' . implode(' -> ', $path));
        }
        $path[] = $currentId;

        $selectRelations = [];
        $children = [];
        foreach ($this->mapping->features->relationMaps[$currentId] ?? [] as $owner) {
            $case = $owner === $resultMap ? null : $owner->getType();
            foreach ([...$owner->getAssociations(), ...$owner->getCollections()] as $childRelation) {
                if ($childRelation->getSelectId() !== null) {
                    $key = RelationQuery::key($owner, $childRelation);
                    $property = $this->assignment($owner, $childRelation);
                    $load = $this->loads[$key] ??= $this->eagerLoad($this->mapping->queries[$key]);
                    $selectRelations[] = new RelationSelect(++$this->selectRelationIndex, $prefix, $load, $property, $case);
                    continue;
                }
                $resultMapId = $childRelation->getJoinedResultMapId();
                if ($resultMapId === null) {
                    continue;
                }
                $target = $this->mapping->resultColumns[$resultMapId]->map;
                $childPrefix = $prefix . ($childRelation->getColumnPrefix() ?? '');
                $children[] = $this->buildRelationNode($target, $childPrefix, $path, $childRelation, $owner, $case);
            }
        }

        return new RelationNode(
            $id,
            $kind,
            $assignment,
            $collection,
            $backref,
            $resultMap,
            $prefix,
            $this->mapping->resultColumns[$currentId]->names(),
            $resultMap->getIdColumns(),
            $selectRelations,
            $children,
            $ownerType,
        );
    }

    private function eagerLoad(RelationQuery $query): DirectSelectPlan|BatchSelectPlan
    {
        $backref = $this->backref($query->parent, $query->relation, $query->target);
        return $query->batchSelect === null
            ? new DirectSelectPlan($query, $backref)
            : new BatchSelectPlan($query, $backref);
    }

    /** Only check a writable property when a read actually hydrates its owner. */
    private function assignment(ResultMapIr $parent, RelationMapIr $relation): PropertyAssignment
    {
        $id = $parent->getId();
        $property = $relation->getProperty();
        if (isset($this->assignments[$id][$property])) {
            return $this->assignments[$id][$property];
        }
        $assignment = PropertyAccessPlanner::assignment($this->mapping->mapper, $parent, $property);
        (new PropertyAccessPlanner($parent))->checkWrite($assignment);
        return $this->assignments[$id][$property] = $assignment;
    }

    private function backref(
        ResultMapIr $parent,
        RelationMapIr $relation,
        ?ResultMapIr $target,
    ): ?PropertyAssignment {
        $name = $relation->getBackref();
        if ($name === null) {
            return null;
        }
        $backref = PropertyAccessPlanner::assignment($this->mapping->mapper, $target, $name);
        try {
            if ($target !== null) {
                (new PropertyAccessPlanner($target))->checkWrite($backref);
            }
        } catch (PropertyPlanException $error) {
            // The backref is declared on the owner's relation, even when the target has no such field.
            throw new PropertyPlanException($parent, $relation->getProperty(), 'Invalid backref to ' . $error->getMessage());
        }
        return $backref;
    }
}
