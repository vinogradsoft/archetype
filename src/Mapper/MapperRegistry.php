<?php
declare(strict_types=1);

namespace Archetype\Mapper;

class MapperRegistry
{
    /** @var array<string, object|callable():object> */
    private array $definitions;
    /** @var array<string, object> */
    private array $instances = [];
    /** @var array<string, true> */
    private array $resolving = [];
    private readonly SharedIdentityMap $identityMap;
    private readonly SharedSnapshotMap $snapshotMap;

    /** @var array<string, int>|null Entity class => insert priority (lower = first) */
    private ?array $aggregateOrder = null;

    /** @param array<string, object|callable():object>|null $mappers */
    public function __construct(
        ?array $mappers = null,
        ?SharedIdentityMap $identityMap = null,
        ?SharedSnapshotMap $snapshotMap = null,
    ) {
        $this->definitions = $mappers ?? [];
        $this->identityMap = $identityMap ?? new SharedIdentityMap();
        $this->snapshotMap = $snapshotMap ?? new SharedSnapshotMap();
    }

    public function getMapper(string $class): object
    {
        if (isset($this->instances[$class])) {
            return $this->instances[$class];
        }
        $definition = $this->definitions[$class] ?? throw new \RuntimeException("Mapper for '{$class}' is not registered.");
        if (isset($this->resolving[$class])) {
            $path = implode(' -> ', [...array_keys($this->resolving), $class]);
            throw new \LogicException("Circular mapper dependency: {$path}");
        }

        $this->resolving[$class] = true;
        try {
            // An invokable mapper is still an object. Use a first-class callable for a factory.
            $mapper = $definition instanceof \Closure || !is_object($definition) ? $definition() : $definition;
            if (!is_object($mapper)) {
                throw new \UnexpectedValueException("Mapper factory for '{$class}' must return an object.");
            }
            if ($mapper instanceof IdentityMapAware) {
                $mapper->setIdentityMap($this->identityMap);
            }
            if ($mapper instanceof SnapshotAware) {
                $mapper->setSnapshotMap($this->snapshotMap);
            }

            unset($this->definitions[$class]);
            return $this->instances[$class] = $mapper;
        } finally {
            unset($this->resolving[$class]);
        }
    }

    /**
     * Automatic detection can encounter unrelated or read-only classes in a shared map.
     * A registered factory must still resolve successfully.
     *
     * @return ($required is true ? WriteGraphMapper : WriteGraphMapper|null)
     */
    public function getWriteMapper(string $class, bool $required = true): ?WriteGraphMapper
    {
        if (!$required && !isset($this->instances[$class]) && !array_key_exists($class, $this->definitions)) {
            return null;
        }
        $mapper = $this->getMapper($class);
        if (!$mapper instanceof WriteGraphMapper) {
            if (!$required) {
                return null;
            }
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
     * @template K of array-key
     * @param array<K, object> $objects
     * @return array<K, object>
     */
    public function sortForInsert(array $objects): array
    {
        return $this->sortByOrder($objects, false);
    }

    /**
     * @template K of array-key
     * @param array<K, object> $objects
     * @return array<K, object>
     */
    public function sortForDelete(array $objects): array
    {
        return $this->sortByOrder($objects, true);
    }

    public function getIdentityMap(): SharedIdentityMap
    {
        return $this->identityMap;
    }

    public function getSnapshotMap(): SharedSnapshotMap
    {
        return $this->snapshotMap;
    }

    /**
     * @template K of array-key
     * @param array<K, object> $objects
     * @return array<K, object>
     */
    private function sortByOrder(array $objects, bool $reverse): array
    {
        if ($this->aggregateOrder === null || $this->aggregateOrder === [] || count($objects) < 2) {
            return $objects;
        }

        $order = $this->aggregateOrder;
        // Stable sorting preserves both the scheduled keys and registration order within a priority.
        uasort($objects, static function (object $a, object $b) use ($order, $reverse): int {
            $left = $order[$a::class] ?? null;
            $right = $order[$b::class] ?? null;
            if ($left === null || $right === null) {
                return ($left === null) <=> ($right === null);
            }
            return $reverse ? $right <=> $left : $left <=> $right;
        });
        return $objects;
    }
}
