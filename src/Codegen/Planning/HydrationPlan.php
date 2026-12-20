<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Null construction bypasses the constructor. An empty list calls it without arguments. */
final readonly class HydrationPlan
{
    /**
     * @param array<string, string|null> $additionalReads Getter or scoped property access for relations and write-only values.
     * @param list<string>|null $constructor
     * @param array<string, HydratedProperty> $properties In assignment order.
     */
    public function __construct(
        public ?array $constructor,
        public array $properties,
        public array $additionalReads,
    ) {}
}
