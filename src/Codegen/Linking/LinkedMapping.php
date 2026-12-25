<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\StatementAnalyzer;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Sql\SqlDialect;

/** @internal Frozen inputs and resolved references for one profile, before contract checks and planning. */
final readonly class LinkedMapping
{
    /** Computed on demand and shared by all consumers of the same selected statement. */
    public StatementAnalyzer $analyzer;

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
        $this->analyzer = new StatementAnalyzer($dialect?->lexerMode() ?? 'portable');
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

    /**
     * Both maps can name the same column. Keep both sources until validation has proved they agree.
     * Relations pass the author to SQL but only check the tenant on each object.
     * @return \Generator<'tenant'|'creator'|'editor', array{string, string, MapColumns<ResultMapIr>|MapColumns<WriteMapIr>}>
     */
    public function policyBindings(ResultMapIr $map, StatementIr $statement, bool $relation = false): \Generator
    {
        $read = $this->resultColumns[$map->getId()];
        $write = $this->writeFor($statement->id, $map);
        // A scoped DELETE reads the tenant, so its fallback must also be distinct from audit fields.
        $audit = !$relation && ($statement->kind !== StatementIr::KIND_DELETE || $statement->tenantColumn !== null);
        foreach ([
            'tenant' => $statement->tenantColumn,
            'creator' => $audit ? $this->mapper->getAuditCreatedByColumn() : null,
            'editor' => $audit ? $this->mapper->getAuditUpdatedByColumn() : null,
        ] as $role => $column) {
            if ($column === null) {
                continue;
            }
            $key = MapColumns::policyKey($column);
            foreach ([$read, $write] as $source) {
                foreach ($source->policyPaths[$key] ?? [] as $path) {
                    yield $role => [$key, $path, $source];
                }
            }
            if ($role === 'tenant' && !isset($read->policyPaths[$key]) && !isset($write->policyPaths[$key])) {
                $param = $statement->tenantParam;
                if ($param !== null && $map->findField($param) !== null) {
                    yield $role => [$key, $param, $read];
                }
            }
        }
    }

    /** @return array{tenant?: string, creator?: string, editor?: string} One path per role after validation. */
    public function policyFields(ResultMapIr $map, StatementIr $statement, bool $relation = false): array
    {
        $fields = [];
        foreach ($this->policyBindings($map, $statement, $relation) as $role => [, $path]) {
            $fields[$role] = $path;
        }
        return $fields;
    }
}
