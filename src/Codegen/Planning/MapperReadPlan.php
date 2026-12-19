<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Per-statement decisions shared by data access, hydration and secondary reads. */
final readonly class MapperReadPlan
{
    /** @var array<string, StatementReadPlan> */
    public array $statements;

    /** @var array<string, LazyRelationPlan> Indexed by owner map and property, even when the owner has no root select. */
    public array $lazy;

    /**
     * @param array<string, RelationQuery> $queries
     * @param array<string, ParameterBindingPlan> $bindings
     */
    public function __construct(MapperIr $mapper, array $queries, array $bindings, MapperFeatures $features)
    {
        $lazy = [];
        foreach ($queries as $key => $query) {
            if ($query->relation->isLazy()) {
                $lazy[$key] = LazyRelationPlanner::plan($query);
            }
        }
        $this->lazy = $lazy;
        $relations = new RelationPlanner($mapper, $queries, $lazy);
        $plans = [];
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                continue;
            }
            $id = $statement->getId();
            $mapId = $statement->getResultMapId();
            $map = $mapId === null ? null : $mapper->getResultMap($mapId)
                ?? throw new \RuntimeException("Unknown resultMap id: {$mapId}");
            $shareRows = isset($features->relationRowSelects[$id]);
            $plans[$id] = new StatementReadPlan(
                $map, $relations->forStatement($statement), $statement->isStream(),
                in_array($statement->getReturnType(), ['array', 'iterable'], true),
                $shareRows, isset($features->trackedSelects[$id]), $statement->getLockMode() !== null,
                $shareRows ? [] : $statement->getPrimaryKeyBindings(),
                $bindings[$id]->modifiers, $mapper->getCriteriaPage($statement) !== null,
            );
        }
        $this->statements = $plans;
    }

    public function select(StatementIr $statement): StatementReadPlan
    {
        return $this->statements[$statement->getId()]
            ?? throw new \LogicException("Missing read plan for '{$statement->getId()}'");
    }
}
