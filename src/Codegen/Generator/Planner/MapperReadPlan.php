<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Per-statement decisions shared by data access, hydration and secondary reads. */
final readonly class MapperReadPlan
{
    /** @var array<string, StatementReadPlan> */
    public array $statements;

    public function __construct(MapperIr $mapper)
    {
        $relations = new RelationPlanner($mapper);
        $secondary = $mapper->relationRowSelects();
        $plans = [];
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                continue;
            }
            $id = $statement->getId();
            $mapId = $statement->getResultMapId();
            $map = $mapId === null ? null : $mapper->getResultMap($mapId)
                ?? throw new \RuntimeException("Unknown resultMap id: {$mapId}");
            $shareRows = isset($secondary[$id]);
            $plans[$id] = new StatementReadPlan(
                $map, $relations->forStatement($statement), $statement->isStream(),
                in_array($statement->getReturnType(), ['array', 'iterable'], true),
                $shareRows, $mapper->tracksIdentity($statement), $statement->getLockMode() !== null,
                $shareRows ? [] : $statement->getPrimaryKeyBindings(),
                self::modifiers($mapper, $statement), $mapper->getCriteriaPage($statement) !== null,
            );
        }
        $this->statements = $plans;
    }

    public function select(StatementIr $statement): StatementReadPlan
    {
        return $this->statements[$statement->getId()]
            ?? throw new \LogicException("Missing read plan for '{$statement->getId()}'");
    }

    /** @return array{criteria?:string, projection?:string, pagination?:string} */
    private static function modifiers(MapperIr $mapper, StatementIr $statement): array
    {
        $names = [];
        foreach ($statement->queryModifiers() as $kind => $id) {
            $signature = $statement->getMethodSignature();
            if ($signature === null) {
                throw new StatementPlanException($statement, ucfirst($kind) . " requires interface method for {$statement->getId()}");
            }
            $names[$kind] = $signature->firstParameterOfClass($mapper->getNamespace() . '\\' . $id)
                ?? throw new StatementPlanException($statement, ucfirst($kind) . " param not found for {$statement->getId()}");
        }
        return $names;
    }
}
