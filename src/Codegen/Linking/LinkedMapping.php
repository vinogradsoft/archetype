<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Sql\SqlDialect;

/** @internal Frozen inputs and resolved references for one profile, before contract checks and planning. */
final readonly class LinkedMapping
{
    /**
     * @param array<string, LinkedStatement> $statements
     * @param array<string, RelationQuery> $queries
     * @param array<string, Discriminator> $discriminators By base map ID.
     */
    public function __construct(
        public MapperIr $mapper,
        public ?SqlDialect $dialect,
        public MapperFeatures $features,
        public MapperSymbols $symbols,
        public WriteGraph $graph,
        public array $statements,
        public array $queries,
        public array $discriminators,
    ) {
        if (!$mapper->isSealed()) {
            throw new \LogicException('A linked mapping requires a sealed mapper.');
        }
    }
}
