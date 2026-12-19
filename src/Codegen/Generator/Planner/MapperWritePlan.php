<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\L2CollectionCacheContractValidator;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Ir\MapperIr;

/** @internal Direct and graph writes share one collection-key analysis for this mapping. */
final readonly class MapperWritePlan
{
    public CollectionCachePlan $collections;
    public DirectWritePlan $direct;
    /** @var array<string, MapWritePlan> Indexed by resultMap ID. */
    public array $operations;

    public function __construct(MapperIr $mapper, public WriteGraphPlan $graph)
    {
        $this->collections = (new L2CollectionCachePlanner())->plan($mapper);
        $mutations = new CollectionCacheMutationPlanner();
        $this->direct = (new L2CollectionCacheContractValidator($mutations))->assertStatementContracts($mapper, $this->collections);
        $this->operations = (new WriteOperationPlanner($mutations))->plan($mapper, $graph, $this->collections);
    }
}
