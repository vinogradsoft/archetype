<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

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
    public bool $checkRowCount;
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

    /**
     * @internal
     * @param list<InsertKeyPlan> $keys
     */
    public function __construct(
        StatementIr $statement,
        ParameterBindingPlan $bindings,
        SqlPlan $sql,
        MapperIr $mapper,
        WriteGraph $graph,
        MapperCachePlan $cache,
        public array $keys,
        public DirectWritePlan $direct,
    ) {
        if (!in_array($statement->getKind(), [self::INSERT, self::UPDATE, self::DELETE], true)) {
            throw new \LogicException("Expected a write for '{$statement->getId()}'");
        }
        parent::__construct($statement, $bindings, $sql);
        $this->insert = $statement->insert;
        $mapId = $statement->getResultMapId();
        $this->map = $mapId === null ? null : $mapper->getResultMap($mapId)
            ?? throw new \LogicException("Unknown resultMap id: {$mapId}");
        $this->result = $this->resolveResult($statement);
        $type = $this->insert?->selectKey?->getResultType() ?? $this->returnType;
        $this->keyType = match ($this->result) {
            DmlResult::ReturningKey, DmlResult::ParameterKey, DmlResult::SelectKey, DmlResult::LastInsertId =>
                $type === 'int' || $type === 'string' ? $type : null,
            default => null,
        };
        $this->bulkParam = $statement->getBulkParam();
        $this->checkRowCount = $this->kind !== self::INSERT && !$direct->isEmpty();
        $this->invalidatesLookups = $graph->invalidatesLookups;
        $this->helper = $graph->dmlHelpers[$this->id] ?? null;
        $this->invalidateQueries = $cache->needsQueryCache() && $statement->isResultCacheEvictEnabled()
            ? $statement->getResultCacheEvictRegions() : null;
        $this->writeMap = $statement->getWriteMapId();
        $this->writeParam = $statement->getWriteParam();
        $this->optimisticLock = $statement->isOptimisticLock();
        $this->versionProperty = $statement->getVersionProperty();
        $this->insertValues = $statement->getInsertPolicyValues();
        $this->auditAssignments = $statement->getAuditUpdateAssignments();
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
            $this->insert?->selectKey?->getKeyFromParam() !== null => DmlResult::ParameterKey,
            $this->sql->selectKey !== null => DmlResult::SelectKey,
            $statement->requiresLastInsertId() => DmlResult::LastInsertId,
            $this->returnType === 'void' => DmlResult::Void,
            $this->returnType === 'bool' => DmlResult::Changed,
            $this->returnType === null || $this->returnType === 'mixed' => DmlResult::Raw,
            default => DmlResult::RowCount,
        };
    }
}
