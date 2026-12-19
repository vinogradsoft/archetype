<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Generator\Planner\MapperReadPlan;
use Archetype\Codegen\Generator\Planner\MapperWritePlan;
use Archetype\Codegen\Generator\Planner\SqlPlan;
use Archetype\Codegen\Generator\Planner\SqlPlanner;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Parser\MapperValidator;

/** A sealed mapper and reusable plans for its selected SQL and fetch profiles. */
final readonly class CompiledMapping
{
    public WriteGraphPlan $writeGraph;
    public MapperWritePlan $writes;
    public MapperReadPlan $reads;
    /** @var array<string, SqlPlan> */
    public array $sql;

    /**
     * @internal Use MappingCompiler for XML and attribute inputs.
     * @param list<array{StatementIr, string}> $lookups
     */
    public function __construct(
        public MapperIr $mapper,
        array $lookups,
        public ?SqlTarget $dialect = null,
    ) {
        $this->writeGraph = (new MapperValidator())->validate($mapper, $lookups, complete: true);
        $this->sql = SqlPlanner::forMapper($mapper, $dialect);
        $this->writes = new MapperWritePlan($mapper, $this->writeGraph);
        $this->reads = new MapperReadPlan($mapper);
    }
}
