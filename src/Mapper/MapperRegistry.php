<?php

namespace Archetype\Mapper;

class MapperRegistry
{

    /**
     * @var array<string, object|callable():object>
     */
    private array $mappers;
    private SharedIdentityMap $identityMap;
    private SharedSnapshotMap $snapshotMap;

    /**
     * @var array<string, int>|null Entity class => insert priority (lower = first)
     */
    private ?array $aggregateOrder = null;

    /**
     * @param array<string, object|callable():object>|null $mappers
     */
    public function __construct(?array $mappers = null, ?SharedIdentityMap $identityMap = null, ?SharedSnapshotMap $snapshotMap = null)
    {
        $this->mappers = $mappers ?? [];
        $this->identityMap = $identityMap ?? new SharedIdentityMap();
        $this->snapshotMap = $snapshotMap ?? new SharedSnapshotMap();
    }

    /**
     * @param string $class
     * @return object
     */
    public function getMapper(string $class): object
    {
        if (!array_key_exists($class, $this->mappers)) {
            throw new \RuntimeException('Mapper is not registered.');
        }

        $mapper = $this->mappers[$class];
        if (is_callable($mapper)) {
            $mapper = $mapper();
            $this->mappers[$class] = $mapper;
        }

        if (!is_object($mapper)) {
            throw new \RuntimeException('Mapper factory did not return object.');
        }
        if ($mapper instanceof IdentityMapAware) {
            $mapper->setIdentityMap($this->identityMap);
        } elseif (method_exists($mapper, 'setIdentityMap')) {
            $mapper->setIdentityMap($this->identityMap);
        }
        if ($mapper instanceof SnapshotAware) {
            $mapper->setSnapshotMap($this->snapshotMap);
        } elseif (method_exists($mapper, 'setSnapshotMap')) {
            $mapper->setSnapshotMap($this->snapshotMap);
        }

        return $mapper;
    }

    public function getWriteMapper(string $class): WriteGraphMapper
    {
        $mapper = $this->getMapper($class);
        if (!$mapper instanceof WriteGraphMapper) {
            throw new \RuntimeException("Mapper for {$class} does not implement WriteGraphMapper.");
        }
        return $mapper;
    }

    /**
     * @param array<string, int> $order Entity class => insert priority (lower = insert first)
     */
    public function setAggregateOrder(array $order): void
    {
        $this->aggregateOrder = $order;
    }

    /**
     * @param array<string|int, object> $objects
     * @return object[]
     */
    public function sortForInsert(array $objects): array
    {
        return $this->sortByOrder($objects, false);
    }

    /**
     * @param array<string|int, object> $objects
     * @return object[]
     */
    public function sortForDelete(array $objects): array
    {
        return $this->sortByOrder($objects, true);
    }

    public function getIdentityMap(): SharedIdentityMap
    {
        return $this->identityMap;
    }

    public function setIdentityMap(SharedIdentityMap $identityMap): void
    {
        $this->identityMap = $identityMap;
    }

    public function getSnapshotMap(): SharedSnapshotMap
    {
        return $this->snapshotMap;
    }

    public function setSnapshotMap(SharedSnapshotMap $snapshotMap): void
    {
        $this->snapshotMap = $snapshotMap;
    }

    /**
     * @param array<string|int, object> $objects
     * @return object[]
     */
    private function sortByOrder(array $objects, bool $reverse): array
    {
        if ($this->aggregateOrder === null || $this->aggregateOrder === []) {
            return array_values($objects);
        }

        $order = $this->aggregateOrder;
        $maxPriority = max($order);
        $defaultPriority = $reverse ? -1 : $maxPriority + 1;

        $indexed = [];
        $position = 0;
        foreach ($objects as $object) {
            $class = $object::class;
            $priority = $order[$class] ?? $defaultPriority;
            $indexed[] = [$priority, $position, $object];
            $position++;
        }

        usort($indexed, static function (array $a, array $b) use ($reverse): int {
            if ($reverse) {
                return $b[0] <=> $a[0] ?: $a[1] <=> $b[1];
            }
            return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
        });

        return array_column($indexed, 2);
    }
}
