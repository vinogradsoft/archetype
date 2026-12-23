<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Cache\SessionEntityCaches;

class MapperRegistry
{
    /** @var array<string, callable(SessionContext):mixed> Results are checked before caching. */
    private array $factories = [];
    /** @var array<string, object> */
    private array $instances = [];
    /** @var array<string, true> */
    private array $resolving = [];

    /** @var array<string, int>|null Entity class => insert priority (lower = first) */
    private ?array $aggregateOrder = null;

    /** @param array<string, object|callable(SessionContext):object> $mappers */
    public function __construct(
        array $mappers = [],
        private readonly SessionContext $context = new SessionContext(),
    ) {
        foreach ($mappers as $class => $definition) {
            // Invokable objects are mappers. Register their first-class callable to use them as factories.
            if ($definition instanceof \Closure || !is_object($definition)) {
                $this->factories[$class] = $definition;
            } else {
                $this->assertContext($class, $definition);
                $this->instances[$class] = $definition;
            }
        }
    }

    private function assertContext(string $class, object $mapper): void
    {
        if ($mapper instanceof ManagedMapper && $mapper->sessionContext() !== $this->context) {
            throw new \InvalidArgumentException(
                $mapper::class . " for '{$class}' belongs to a different SessionContext. "
                . 'Pass the same context to the mapper and MapperRegistry or use the context supplied to the factory.'
            );
        }
    }

    public function getMapper(string $class): object
    {
        if (isset($this->instances[$class])) {
            return $this->instances[$class];
        }
        $factory = $this->factories[$class] ?? throw new \RuntimeException("Mapper for '{$class}' is not registered.");
        if (isset($this->resolving[$class])) {
            $path = implode(' -> ', [...array_keys($this->resolving), $class]);
            throw new \LogicException("Circular mapper dependency: {$path}");
        }

        $this->resolving[$class] = true;
        try {
            $mapper = $factory($this->context);
            if (!is_object($mapper)) {
                throw new \UnexpectedValueException("Mapper factory for '{$class}' must return an object.");
            }
            $this->assertContext($class, $mapper);
            unset($this->factories[$class]);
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
        if (!$required && !isset($this->instances[$class]) && !array_key_exists($class, $this->factories)) {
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
        return $this->context->identityMap;
    }

    public function getSnapshotMap(): SharedSnapshotMap
    {
        return $this->context->snapshotMap;
    }

    /** @internal A manual write can affect a type cached by another mapper in the same session. */
    public function getEntityCaches(): ?SessionEntityCaches
    {
        return $this->context->entityCaches;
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
