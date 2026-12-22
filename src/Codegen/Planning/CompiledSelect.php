<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\ScalarType;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedStatement;

/** A stream is visible to the caller. An internal cursor can still produce a buffered graph. */
final readonly class CompiledSelect extends CompiledStatement
{
    public SelectOptionsIr $options;
    public SelectResult $result;
    public ?ScalarType $scalarCast;
    public ?ResultMapIr $map;
    public bool $cursor;
    public bool $rowTransaction;
    public bool $shareRows;
    public bool $tracksIdentity;
    public bool $reuseIdentity;
    public bool $runtimeOptions;
    public bool $pageWithCriteria;
    public ?QueryCachePlan $queryCache;

    /** @internal */
    public function __construct(
        LinkedStatement $linked,
        ParameterBindingPlan $bindings,
        SqlPlan $sql,
        MapperFeatures $features,
        public ?RelationPlan $relations,
        public ?PrimaryKeyLookup $lookup,
    ) {
        $statement = $linked->statement;
        if ($statement->kind !== StatementIr::KIND_SELECT) {
            throw new \LogicException("Expected a SELECT for '{$statement->id}'");
        }
        parent::__construct($statement, $bindings, $sql);
        $this->options = $statement->select;
        $this->scalarCast = ScalarType::tryFrom($this->options->resultType ?? '');
        $this->map = $linked->resultMap;
        $many = $this->options->stream || in_array($this->returnType, ['array', 'iterable'], true)
            || (($this->returnType ?? 'mixed') === 'mixed' && isset($features->collectionSelects[$this->id]));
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
        $this->reuseIdentity = !$this->shareRows && $lookup?->reuseIdentity;
        $this->runtimeOptions = $this->options->hasRuntimeOptions();
        $this->pageWithCriteria = $linked->criteria !== null && $linked->pagination?->getMode() === PaginationIr::MODE_OFFSET;
        $ttl = $this->options->resultCacheTtl;
        $this->queryCache = $ttl === null ? null
            : new QueryCachePlan($this->options->resultCacheMode, $ttl, $this->options->resultCacheRegion);
    }
}
