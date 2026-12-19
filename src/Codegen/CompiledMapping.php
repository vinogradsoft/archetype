<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Parser\MapperValidator;

/** The sealed mapper and the exact graph whose generated method names passed validation. */
final readonly class CompiledMapping
{
    public WriteGraphPlan $writeGraph;

    /**
     * @internal Use MappingCompiler for XML and attribute inputs.
     * @param list<array{StatementIr, string}> $lookups
     */
    public function __construct(public MapperIr $mapper, array $lookups)
    {
        $this->writeGraph = (new MapperValidator())->validate($mapper, $lookups, complete: true);
    }
}
