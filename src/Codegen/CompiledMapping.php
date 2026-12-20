<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\CriteriaPlan;
use Archetype\Codegen\Planning\LazyRelationPlan;
use Archetype\Codegen\Planning\MapperCachePlan;
use Archetype\Codegen\Planning\MapperObjectPlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Sql\SqlDialect;

/** A sealed mapper and reusable plans for its selected SQL and fetch profiles. */
final readonly class CompiledMapping
{
    /**
     * @internal Use MappingCompiler to create a consistent set of plans.
     * @param array<string, CompiledSelect|CompiledDml> $statements Selected methods in declaration order.
     * @param array<string, CriteriaPlan> $criteria Indexed by criteria ID.
     * @param array<string, LazyRelationPlan> $lazy Indexed by owner map and property.
     */
    public function __construct(
        public MapperIr $mapper,
        public ?SqlDialect $dialect,
        public MapperSymbols $symbols,
        public array $statements,
        public array $criteria,
        public MapperCachePlan $cache,
        public MapperWritePlan $writes,
        public array $lazy,
        public MapperObjectPlan $objects,
    ) {
        if (!$mapper->isSealed() || array_keys($statements) !== array_keys($mapper->getStatements())
            || array_keys($criteria) !== array_keys($mapper->getCriteriaList())) {
            throw new \LogicException('Compiled plans must cover the sealed mapper in declaration order.');
        }
    }

    public function statement(string $id): CompiledSelect|CompiledDml
    {
        return $this->statements[$id] ?? throw new \OutOfBoundsException("Unknown compiled statement '{$id}'");
    }

    public function select(string $id): CompiledSelect
    {
        $statement = $this->statement($id);
        return $statement instanceof CompiledSelect ? $statement
            : throw new \LogicException("Expected a SELECT for '{$id}'");
    }

    public function dml(string $id): CompiledDml
    {
        $statement = $this->statement($id);
        return $statement instanceof CompiledDml ? $statement
            : throw new \LogicException("Expected a write for '{$id}'");
    }
}
