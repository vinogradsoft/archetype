<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\EmbeddedMapping;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/**
 * @internal Null construction bypasses the constructor. An empty list calls it without arguments.
 * @template-covariant T of ResultMapIr|EmbeddableMapIr
 */
final readonly class HydrationPlan
{
    /** @var array<string, true> Properties supplied by the row, before loading relations. */
    public array $loaded;
    public EmbeddedNullPolicy $nullPolicy;

    /**
     * @param T $map
     * @param array<string, EmbeddedMapping> $embedded Linked uses in assignment order.
     * @param list<string> $columns Local aliases including expanded prefixes.
     * @param array<string, MappedPath> $paths Only reads used by snapshots, keys and writes.
     * @param list<string>|null $constructor
     * @param bool $allocateWithReflection Bypassing a possible constructor requires reflection.
     * @param bool $bindHydrator Whether the row hydrator runs in the mapped class's scope.
     * @param array<string, HydratedProperty> $properties In assignment order.
     * @param list<string> $initialProperties Unmapped slots a constructor or setter could initialize.
     * @param list<string> $completionProperties Slots a setter or hook could affect when completing a partial read.
     */
    public function __construct(
        public ResultMapIr|EmbeddableMapIr $map,
        public array $embedded,
        public array $columns,
        public ?array $constructor,
        public bool $allocateWithReflection,
        public bool $bindHydrator,
        public array $properties,
        public array $paths,
        public array $initialProperties,
        public array $completionProperties,
    ) {
        $this->loaded = array_fill_keys(array_keys($properties), true);
        $this->nullPolicy = match (true) {
            $map instanceof EmbeddableMapIr && $map->isNullIfAll() => EmbeddedNullPolicy::All,
            $map instanceof EmbeddableMapIr && $map->isNullIfAny() => EmbeddedNullPolicy::Any,
            default => EmbeddedNullPolicy::Never,
        };
    }
}
