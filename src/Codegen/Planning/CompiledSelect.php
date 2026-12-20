<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;

/** A stream is visible to the caller. An internal cursor can still produce a buffered graph. */
final readonly class CompiledSelect extends CompiledStatement
{
    public SelectOptionsIr $options;
    public SelectResult $result;
    public ?ResultMapIr $map;
    public bool $cursor;
    public bool $rowTransaction;
    public bool $shareRows;
    public bool $tracksIdentity;
    /** @var array<string, string> Parameters in primary key order. */
    public array $lookup;
    public bool $runtimeOptions;
    public bool $pageWithCriteria;
    public ?QueryCachePlan $queryCache;

    /** @internal */
    public function __construct(
        StatementIr $statement,
        ParameterBindingPlan $bindings,
        SqlPlan $sql,
        MapperIr $mapper,
        MapperFeatures $features,
        public ?RelationPlan $relations,
    ) {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            throw new \LogicException("Expected a SELECT for '{$statement->getId()}'");
        }
        parent::__construct($statement, $bindings, $sql);
        $this->options = $statement->select ?? new SelectOptionsIr();
        $mapId = $statement->getResultMapId();
        $this->map = $mapId === null ? null : $mapper->getResultMap($mapId)
            ?? throw new \LogicException("Unknown resultMap id: {$mapId}");
        $many = $this->options->stream || in_array($this->returnType, ['array', 'iterable'], true);
        $this->result = match (true) {
            $this->map !== null => $many ? SelectResult::Entities : SelectResult::Entity,
            // A raw SELECT returns all rows even for a mixed or implicit return type.
            $this->options->resultType === 'array' => SelectResult::Rows,
            $many => SelectResult::Values,
            default => SelectResult::Value,
        };
        $this->cursor = $relations?->usesCursor() ?? false;
        $this->shareRows = isset($features->relationRowSelects[$this->id]);
        $this->tracksIdentity = isset($features->trackedSelects[$this->id]);
        $this->rowTransaction = $relations === null && $this->tracksIdentity;
        $this->lookup = $this->shareRows ? [] : $statement->getPrimaryKeyBindings();
        $this->runtimeOptions = $statement->hasRuntimeSelectOptions();
        $this->pageWithCriteria = $mapper->getCriteriaPage($statement) !== null;
        $ttl = $this->options->resultCacheTtl;
        $this->queryCache = $ttl === null ? null
            : new QueryCachePlan($this->options->resultCacheMode, $ttl, $this->options->resultCacheRegion);
    }
}
