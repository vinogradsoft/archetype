<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Planning\ParameterBindingPlan;
use Archetype\Codegen\Planning\RelationQuery;
use Archetype\Codegen\Planning\WriteGraphPlan;

/** @internal Cross-references resolved while checking statement contracts. */
final readonly class LinkedMapping
{
    /**
     * @param array<string, ParameterBindingPlan> $bindings
     * @param array<string, RelationQuery> $queries
     */
    public function __construct(
        public MapperFeatures $features,
        public MapperSymbols $symbols,
        public WriteGraphPlan $graph,
        public array $bindings,
        public array $queries,
    ) {}
}
