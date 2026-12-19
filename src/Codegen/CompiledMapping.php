<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Planning\MapperCachePlan;
use Archetype\Codegen\Planning\MapperObjectPlan;
use Archetype\Codegen\Planning\MapperReadPlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\ParameterBindingPlan;
use Archetype\Codegen\Planning\SqlPlan;
use Archetype\Codegen\Planning\WriteGraphPlan;
use Archetype\Database\SqlDialect;

/** A sealed mapper and reusable plans for its selected SQL and fetch profiles. */
final readonly class CompiledMapping
{
    /**
     * @internal Use MappingCompiler to create a consistent set of plans.
     * @param array<string, ParameterBindingPlan> $bindings
     * @param array<string, SqlPlan> $sql
     */
    public function __construct(
        public MapperIr $mapper,
        public ?SqlDialect $dialect,
        public MapperSymbols $symbols,
        public WriteGraphPlan $writeGraph,
        public array $bindings,
        public array $sql,
        public MapperCachePlan $cache,
        public MapperWritePlan $writes,
        public MapperReadPlan $reads,
        public MapperObjectPlan $objects,
    ) {}
}
