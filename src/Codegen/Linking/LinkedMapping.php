<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Sql\SqlDialect;

/** @internal Frozen inputs and resolved references for one profile, before contract checks and planning. */
final readonly class LinkedMapping
{
    /**
     * @param array<string, LinkedStatement> $statements
     * @param array<string, PrimaryKeyLookup> $lookups By result map ID.
     * @param array<string, RelationQuery> $queries
     * @param array<string, Discriminator> $discriminators By base map ID.
     * @param array<string, MapColumns<ResultMapIr>> $resultColumns
     * @param array<string, MapColumns<WriteMapIr>> $writeColumns
     */
    public function __construct(
        public MapperIr $mapper,
        public ?SqlDialect $dialect,
        public MapperFeatures $features,
        public MapperSymbols $symbols,
        public WriteGraph $graph,
        public array $statements,
        public array $queries,
        public array $lookups,
        public array $discriminators,
        public array $resultColumns,
        public array $writeColumns,
    ) {
        if (!$mapper->isSealed()) {
            throw new \LogicException('A linked mapping requires a sealed mapper.');
        }
    }

    /**
     * The declarations a row can activate, including the selected discriminator case.
     * @return \Generator<int, array{ResultMapIr, RelationMapIr, ?RelationQuery}>
     */
    public function readRelations(string $mapId): \Generator
    {
        foreach ($this->features->relationMaps[$mapId] ?? [] as $owner) {
            foreach ([...$owner->getAssociations(), ...$owner->getCollections()] as $relation) {
                $query = $relation->getSelectId() === null ? null : $this->queries[RelationQuery::key($owner, $relation)];
                yield [$owner, $relation, $query];
            }
        }
    }

    /** @return MapColumns<WriteMapIr>|null Only the write map for this side of a relation or CRUD operation. */
    public function writeFor(string $statementId, ResultMapIr $map): ?MapColumns
    {
        $write = $this->statements[$statementId]->writeMap;
        return $write !== null && $write->type === $this->resultColumns[$map->getId()]->type ? $write : null;
    }
}
