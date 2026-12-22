<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;

/** @internal Shared graph and operations in result map order. */
final readonly class MapperWritePlan
{
    /** @var array<string, SingleRowUpdatePlan> Shared by direct and graph calls to the same statement. */
    public array $updates;

    /** @param array<string, MapWritePlan> $operations Indexed by resultMap ID. */
    public function __construct(
        public WriteGraph $graph,
        public array $operations,
    ) {
        $updates = [];
        foreach ($operations as $map) {
            $operation = $map->update;
            if ($operation?->singleRow !== null) {
                $updates[$operation->steps[0]->statementId] = $operation->singleRow;
            }
        }
        $this->updates = $updates;
    }
}
