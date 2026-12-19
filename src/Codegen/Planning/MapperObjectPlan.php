<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Construction, refresh and snapshot access share the same property descriptions. */
final readonly class MapperObjectPlan
{
    /**
     * @param array<string, HydrationPlan> $results
     * @param array<string, HydrationPlan> $embedded
     */
    public function __construct(
        public array $results,
        public array $embedded,
    ) {}

    public function forMap(ResultMapIr|EmbeddableMapIr $map): HydrationPlan
    {
        return $map instanceof ResultMapIr ? $this->results[$map->getId()] : $this->embedded[$map->getId()];
    }
}
