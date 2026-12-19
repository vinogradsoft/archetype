<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Cross-aggregate ordering belongs to the entire input set. */
final readonly class AggregateOrderPlan
{
    public string $className;
    /** @var array<string, int> Entity class => insertion priority (lower = insert first). */
    public array $priorities;

    /** @param array<array-key, CompiledMapping> $mappings */
    public function __construct(array $mappings)
    {
        $mappers = array_map(static fn(CompiledMapping $input): MapperIr => $input->mapper, $mappings);
        $namespaces = array_map(static fn(MapperIr $map): string => $map->getNamespace(), array_values($mappers));
        $prefix = $this->commonNamespacePrefix($namespaces);
        $this->className = ($prefix === '' ? '' : $prefix . '\\') . 'Generated\\AggregateOrder';

        $ownedTypes = $this->collectOwnedTypes($mappers);
        $rootTypes = $this->collectRootTypes($mappers, $ownedTypes);
        $graph = $this->buildDependencyGraph($mappers, $ownedTypes, $rootTypes);
        $this->priorities = $this->topologicalSort($graph, $rootTypes);
    }

    /**
     * @param MapperIr[] $mappers
     * @return array<string, true> Set of types that are owned by another entity
     */
    private function collectOwnedTypes(array $mappers): array
    {
        $owned = [];
        foreach ($mappers as $mapper) {
            foreach ($mapper->getResultMaps() as $resultMap) {
                $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
                foreach ($relations as $relation) {
                    if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                        continue;
                    }
                    $targetMap = $this->resolveRelationTarget($mapper, $relation);
                    if ($targetMap !== null) {
                        $owned[ltrim($targetMap->getType(), '\\')] = true;
                    }
                }
            }
        }
        return $owned;
    }

    /**
     * @param MapperIr[] $mappers
     * @param array<string, true> $ownedTypes
     * @return array<string, true> Set of aggregate root types
     */
    private function collectRootTypes(array $mappers, array $ownedTypes): array
    {
        $roots = [];
        foreach ($mappers as $mapper) {
            foreach ($mapper->getResultMaps() as $resultMap) {
                $type = ltrim($resultMap->getType(), '\\');
                if (!isset($ownedTypes[$type])) {
                    $roots[$type] = true;
                }
            }
        }
        return $roots;
    }

    /**
     * Builds a dependency graph between aggregate root types.
     * An edge A -> B means "A references B, so B must be inserted before A".
     *
     * @param MapperIr[] $mappers
     * @param array<string, true> $ownedTypes
     * @param array<string, true> $rootTypes
     * @return array<string, array<string, true>> type => set of dependencies
     */
    private function buildDependencyGraph(array $mappers, array $ownedTypes, array $rootTypes): array
    {
        $graph = [];
        foreach (array_keys($rootTypes) as $type) {
            $graph[$type] = [];
        }

        foreach ($mappers as $mapper) {
            foreach ($mapper->getResultMaps() as $resultMap) {
                $ownerType = ltrim($resultMap->getType(), '\\');
                $ownerRoot = $this->findRoot($ownerType, $rootTypes);
                if ($ownerRoot === null) {
                    continue;
                }

                $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
                foreach ($relations as $relation) {
                    if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_REFERENCE) {
                        continue;
                    }
                    $targetMap = $this->resolveRelationTarget($mapper, $relation);
                    if ($targetMap === null) {
                        continue;
                    }
                    $targetType = ltrim($targetMap->getType(), '\\');
                    $targetRoot = $this->findRoot($targetType, $rootTypes);
                    if ($targetRoot === null || $targetRoot === $ownerRoot) {
                        continue;
                    }
                    $graph[$ownerRoot][$targetRoot] = true;
                }
            }
        }

        return $graph;
    }

    /**
     * @param array<string, true> $rootTypes
     */
    private function findRoot(string $type, array $rootTypes): ?string
    {
        return isset($rootTypes[$type]) ? $type : null;
    }

    /**
     * @param array<string, array<string, true>> $graph
     * @param array<string, true> $rootTypes
     * @return array<string, int>
     */
    private function topologicalSort(array $graph, array $rootTypes): array
    {
        $depCount = [];
        foreach (array_keys($rootTypes) as $type) {
            $depCount[$type] = isset($graph[$type]) ? count($graph[$type]) : 0;
        }

        $queue = [];
        foreach ($depCount as $type => $degree) {
            if ($degree === 0) {
                $queue[] = $type;
            }
        }
        sort($queue);

        $order = [];
        $priority = 0;
        while ($queue !== []) {
            $current = array_shift($queue);
            $order[$current] = $priority++;

            foreach (array_keys($graph) as $type) {
                if (!isset($graph[$type][$current])) {
                    continue;
                }
                unset($graph[$type][$current]);
                $depCount[$type]--;
                if ($depCount[$type] === 0) {
                    $queue[] = $type;
                    sort($queue);
                }
            }
        }

        if (count($order) !== count($rootTypes)) {
            $missing = array_diff(array_keys($rootTypes), array_keys($order));
            throw new \RuntimeException(
                'Circular cross-aggregate dependency detected among: ' . implode(', ', $missing)
            );
        }

        return $order;
    }

    private function resolveRelationTarget(MapperIr $mapper, RelationMapIr $relation): ?ResultMapIr
    {
        $id = $relation->getResultMapId();
        if ($id !== null) {
            return $mapper->getResultMap($id);
        }
        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            return null;
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return null;
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return null;
        }
        return $mapper->getResultMap($resultMapId);
    }

    /**
     * @param list<string> $namespaces
     */
    private function commonNamespacePrefix(array $namespaces): string
    {
        if ($namespaces === []) {
            return '';
        }
        $segments = array_map(
            static fn(string $ns): array => $ns === '' ? [] : explode('\\', trim($ns, '\\')),
            $namespaces
        );
        $prefix = array_shift($segments);
        foreach ($segments as $parts) {
            $limit = min(count($prefix), count($parts));
            $i = 0;
            while ($i < $limit && $prefix[$i] === $parts[$i]) {
                $i++;
            }
            $prefix = array_slice($prefix, 0, $i);
            if ($prefix === []) {
                break;
            }
        }
        return implode('\\', $prefix);
    }
}
