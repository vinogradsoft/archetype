<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;

/** @internal Direct and graph writes share one collection-key analysis for this mapping. */
final readonly class MapperWritePlan
{
    public DirectWritePlan $direct;
    /** @var array<string, list<InsertKeyPlan>> Indexed by statement ID. */
    public array $keys;
    /** @var array<string, MapWritePlan> Indexed by resultMap ID. */
    public array $operations;

    /** @param array<string, ParameterBindingPlan> $bindings */
    public function __construct(
        MapperIr $mapper,
        public WriteGraphPlan $graph,
        array $bindings,
        CollectionCachePlan $collections,
    ) {
        $this->keys = InsertKeyPlanner::forStatements($mapper);
        $mutations = new CollectionCacheMutationPlanner(new CollectionKeyResolver($bindings));
        $this->direct = (new L2CollectionCacheContractValidator($mutations))->assertStatementContracts($mapper, $collections);
        $this->operations = (new WriteOperationPlanner($mutations))->plan($mapper, $graph, $collections);
    }
}
