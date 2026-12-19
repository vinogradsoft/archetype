<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Null construction bypasses the constructor. An empty list calls it without arguments. */
final readonly class HydrationPlan
{
    /**
     * @param list<string>|null $constructor
     * @param array<string, HydratedProperty> $properties In assignment order.
     */
    public function __construct(
        public ?array $constructor,
        public array $properties,
        // Relations and write-only values (e.g. the previous owner ID) have no field mapping.
        public bool $useGettersForUnmappedReads,
    ) {}
}
