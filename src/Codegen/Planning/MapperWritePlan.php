<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Shared graph and operations in result map order. */
final readonly class MapperWritePlan
{
    /** @param array<string, MapWritePlan> $operations Indexed by resultMap ID. */
    public function __construct(
        public WriteGraphPlan $graph,
        public array $operations,
    ) {}
}
