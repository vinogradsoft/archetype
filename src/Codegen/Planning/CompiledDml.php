<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedStatement;

/** A direct write. Graph calls reference its ID and keep their own snapshot and version checks. */
final readonly class CompiledDml extends CompiledStatement
{
    public const string INSERT = StatementIr::KIND_INSERT;
    public const string UPDATE = StatementIr::KIND_UPDATE;
    public const string DELETE = StatementIr::KIND_DELETE;

    public DmlResult $result;
    public ?InsertOptionsIr $insert;
    public ?ResultMapIr $map;
    public ?string $keyType;
    public ?string $bulkParam;
    /** Null keeps standalone bulk writes streaming, without per-row bookkeeping. */
    public ?BulkWritePlan $trackedBulk;
    /** Ordinary managed writes need a scope check only around application accessors. */
    public bool $guardBindings;
    /** @var array<string, ParameterBinding> SQL names that can read a prepared object key again. */
    public array $keyInputs;
    public bool $checkRowCount;
    /** A private graph helper must confirm the row before projecting the direct method's result. */
    public bool $confirmGraphRow;
    public bool $captureBindings;
    public bool $invalidatesLookups;
    public ?string $helper;
    /** @var string[]|null Null disables invalidation, an empty list invalidates all regions. */
    public ?array $invalidateQueries;
    public ?string $writeMap;
    public ?string $writeParam;
    public bool $optimisticLock;
    public ?string $versionProperty;
    /** @var array<string, string> */
    public array $insertValues;
    /** @var string[] */
    public array $auditAssignments;
    /** @var array<string, array<string, true>> Object properties bound by a direct full update. */
    public array $requiredProperties;

    /**
     * @internal
     * @param list<InsertKeyPlan> $keys
     */
    public function __construct(
        LinkedStatement $linked,
        ParameterBindingPlan $bindings,
        SqlPlan $sql,
        WriteGraph $graph,
        MapperCachePlan $cache,
        public array $keys,
        public DirectWritePlan $direct,
        public ?SingleRowUpdatePlan $singleRow,
    ) {
        $statement = $linked->statement;
        if (!in_array($statement->kind, [self::INSERT, self::UPDATE, self::DELETE], true)) {
            throw new \LogicException("Expected a write for '{$statement->id}'");
        }
        parent::__construct($statement, $bindings, $sql);
        $this->insert = $statement->insert;
        $this->map = $linked->resultMap;
        $this->result = $this->resolveResult($statement);
        $type = $this->insert->selectKey->resultType ?? $this->returnType;
        $this->keyType = match ($this->result) {
            DmlResult::ReturningKey, DmlResult::ParameterKey, DmlResult::SelectKey, DmlResult::LastInsertId =>
                $type === 'int' || $type === 'string' ? $type : null,
            default => null,
        };
        $write = $statement->write;
        $this->bulkParam = $write->bulkParam;
        $this->captureBindings = $singleRow !== null || $direct->needsBindings;
        $this->confirmGraphRow = isset($graph->dmlHelpers[$this->id]) && $this->kind !== self::DELETE
            && $statement->hasWriteContext();
        $this->checkRowCount = $this->confirmGraphRow || $singleRow !== null || $direct->hasUpsertEffects
            || ($this->kind !== self::INSERT && !$direct->isEmpty());
        $this->invalidatesLookups = $singleRow === null && $direct->entityKeys === [] && $graph->invalidatesLookups;
        $this->helper = $graph->dmlHelpers[$this->id] ?? null;
        $this->trackedBulk = $this->bulkParam !== null && (!$direct->isEmpty() || $this->helper !== null)
            ? new BulkWritePlan($this->bulkParam, $sql, $direct, $graph->batchTargets[$this->id] ?? []) : null;
        $this->invalidateQueries = $cache->needsQueryCache() && $write->cacheEvict ? $write->cacheEvictRegions : null;
        $this->guardBindings = $this->bulkParam === null
            && ($this->invalidatesLookups || $singleRow !== null || !$direct->isEmpty() || $this->invalidateQueries !== null)
            && $bindings->canInvokeApplication();
        $keysByInput = [];
        if ($this->guardBindings && !$direct->hasUpsertEffects && (!$direct->isEmpty() || $this->invalidatesLookups)) {
            foreach ($sql->keys as $path => $key) {
                $input = $bindings->inputs[$path] ?? null;
                if ($input?->read !== null && $input->type?->className() !== null) {
                    $keysByInput[$key] = $input;
                }
            }
        }
        $this->keyInputs = $keysByInput;
        $this->writeMap = $write->writeMapId;
        $this->writeParam = $write->writeParam;
        $this->optimisticLock = $statement->update->optimisticLock ?? false;
        $this->versionProperty = $statement->update?->versionProperty;
        $this->insertValues = $statement->insert->policyValues ?? [];
        $this->auditAssignments = $statement->update->auditAssignments ?? [];
        $required = [];
        if ($this->kind === self::UPDATE && !$statement->hasFieldMask()) {
            foreach ($bindings->inputs as $binding) {
                if ($binding->read !== null && $this->signature?->parameterClass($binding->root) !== null) {
                    $required[$binding->root][$binding->read->property] = true;
                }
            }
        }
        $this->requiredProperties = $required;
    }

    /** A confirmed update already maintains the snapshot used to recover the old owner. */
    public function collectionSnapshot(CrudEvictionPlan $eviction): SnapshotAction
    {
        return match (true) {
            $eviction->identity === null || $this->singleRow !== null => SnapshotAction::NONE,
            $this->kind === self::DELETE => SnapshotAction::REMOVE,
            $eviction->removesChangedSnapshot() => SnapshotAction::REMOVE_IF_KEY_CHANGED,
            default => SnapshotAction::NONE,
        };
    }

    private function resolveResult(StatementIr $statement): DmlResult
    {
        if ($this->insert?->returning === '*') {
            if ($this->map === null) {
                return $this->returnType === 'iterable' ? DmlResult::Rows : DmlResult::Row;
            }
            return match (true) {
                in_array($this->returnType, ['array', 'iterable'], true) => DmlResult::Entities,
                $this->insert->assignToParam !== null => DmlResult::Assign,
                default => DmlResult::Entity,
            };
        }
        return match (true) {
            $this->insert?->returning !== null => DmlResult::ReturningKey,
            $this->insert?->selectKey?->keyFromParam !== null => DmlResult::ParameterKey,
            $this->sql->selectKey !== null => DmlResult::SelectKey,
            $statement->requiresLastInsertId() => DmlResult::LastInsertId,
            $this->returnType === 'void' => DmlResult::Void,
            $this->returnType === 'bool' => DmlResult::Changed,
            $this->returnType === null || $this->returnType === 'mixed' => DmlResult::Raw,
            default => DmlResult::RowCount,
        };
    }
}
