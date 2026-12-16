<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/**
 * @phpstan-type LockMode self::LOCK_UPDATE|self::LOCK_SHARE
 * @phpstan-type LockWait self::LOCK_WAIT_NOWAIT|self::LOCK_WAIT_SKIP_LOCKED
 */
final class StatementIr
{
    public const string KIND_SELECT = 'select';
    public const string KIND_INSERT = 'insert';
    public const string KIND_UPDATE = 'update';
    public const string KIND_DELETE = 'delete';
    public const string LOCK_UPDATE = 'update';
    public const string LOCK_SHARE = 'share';
    public const string LOCK_WAIT_NOWAIT = 'nowait';
    public const string LOCK_WAIT_SKIP_LOCKED = 'skip_locked';
    public const string RESULT_CACHE_MODE_NORMAL = 'normal';
    public const string RESULT_CACHE_MODE_GET = 'get';
    public const string RESULT_CACHE_MODE_PUT = 'put';
    public const string RESULT_CACHE_MODE_REFRESH = 'refresh';

    /** @var ParamIr[] */
    private array $params = [];

    private ?string $returnType = null;
    private bool $returnAllowsNull = false;
    private ?string $selectResultType = null;
    private ?SelectKeyIr $selectKey = null;
    private ?string $returning = null;
    private ?string $writeMapId = null;
    private ?string $writeParam = null;
    private ?string $assignToParam = null;
    private bool $optimisticLock = false;
    private ?string $versionProperty = null;
    /** @var LockMode|null */
    private ?string $lockMode = null;
    /** @var LockWait|null */
    private ?string $lockWait = null;
    private bool $stream = false;
    private bool $readOnly = false;
    private bool $noIdentity = false;
    /** @var array<string,string> Parameter => property in resultMap ID order. */
    private array $primaryKeyBindings = [];
    private ?int $resultCacheTtl = null;
    private ?string $resultCacheRegion = null;
    /** @var self::RESULT_CACHE_MODE_* */
    private string $resultCacheMode = self::RESULT_CACHE_MODE_NORMAL;
    private bool $resultCacheEvict = true;
    /** @var string[] */
    private array $resultCacheEvictRegions = [];
    private ?string $softDeleteColumn = null;
    private ?string $withDeletedParam = null;
    private ?string $policyScopeParam = null;
    private ?string $tenantColumn = null;
    private ?string $tenantParam = null;
    /** @var string[] */
    private array $globalFilters = [];
    /** @var string[] */
    private array $globalFilterParams = [];
    /** @var array<string, string> Column => SQL expression, in insertion order. */
    private array $insertPolicyValues = [];
    /** @var string[] */
    private array $auditUpdateAssignments = [];
    /** @var string[] */
    private array $auditBindParams = [];
    private ?string $bulkParam = null;
    private ?string $upsertDialect = null;
    /** @var string[] */
    private array $upsertConflictColumns = [];
    /** @var string[] */
    private array $upsertUpdateColumns = [];
    private ?string $criteriaId = null;
    private ?string $projectionId = null;
    private ?string $paginationId = null;
    /** @var array<\Archetype\Codegen\Ir\Sql\SqlNode>|null */
    private ?array $sqlNodes = null;
    /** @var string[] */
    private array $testParams = [];
    /** @var array<string, array<string, ?string>> */
    private array $foreachCollections = [];
    /** @var string[] */
    private array $bindNames = [];
    /** @var string[] */
    private array $bindParams = [];
    /** @var string[]|null */
    private ?array $paramOrder = null;
    /** @var string[] */
    private array $textParams = [];
    private ?string $textSubstitution = null;
    private ?string $profile = null;

    public function __construct(
        private readonly string $kind,
        private readonly string $id,
        private readonly string $sql,
        private readonly string $client = 'default',
        private readonly ?string $resultMapId = null
    ) {}

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    public function getClient(): string
    {
        return $this->client;
    }

    public function getResultMapId(): ?string
    {
        return $this->resultMapId;
    }

    public function setCriteriaId(?string $criteriaId): void
    {
        $this->criteriaId = $criteriaId;
    }

    public function getCriteriaId(): ?string
    {
        return $this->criteriaId;
    }

    public function setProjectionId(?string $projectionId): void
    {
        $this->projectionId = $projectionId;
    }

    public function getProjectionId(): ?string
    {
        return $this->projectionId;
    }

    public function setPaginationId(?string $paginationId): void
    {
        $this->paginationId = $paginationId;
    }

    public function getPaginationId(): ?string
    {
        return $this->paginationId;
    }

    public function addParam(ParamIr $param): void
    {
        $this->params[] = $param;
    }

    public function setSelectKey(SelectKeyIr $selectKey): void
    {
        $this->selectKey = $selectKey;
    }

    public function getSelectKey(): ?SelectKeyIr
    {
        return $this->selectKey;
    }

    public function requiresLastInsertId(): bool
    {
        if ($this->kind !== self::KIND_INSERT || $this->returning !== null) {
            return false;
        }
        if ($this->selectKey !== null) {
            return $this->selectKey->getKeyFromParam() === null && $this->selectKey->getSql() === '';
        }
        return $this->returnType === 'int' || $this->returnType === 'string';
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    public function setSqlNodes(array $nodes): void
    {
        $this->sqlNodes = $nodes;
    }

    /**
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>|null
     */
    public function getSqlNodes(): ?array
    {
        return $this->sqlNodes;
    }

    public function isDynamic(): bool
    {
        return $this->sqlNodes !== null;
    }

    public function setReturning(string $returning): void
    {
        $this->returning = $returning;
    }

    public function getReturning(): ?string
    {
        return $this->returning;
    }

    public function setWriteMapId(?string $writeMapId): void
    {
        $this->writeMapId = $writeMapId;
    }

    public function getWriteMapId(): ?string
    {
        return $this->writeMapId;
    }

    public function setWriteParam(?string $writeParam): void
    {
        $this->writeParam = $writeParam;
    }

    public function getWriteParam(): ?string
    {
        return $this->writeParam;
    }

    public function setAssignToParam(?string $assignToParam): void
    {
        $this->assignToParam = $assignToParam;
    }

    public function getAssignToParam(): ?string
    {
        return $this->assignToParam;
    }

    public function setOptimisticLock(bool $value): void
    {
        $this->optimisticLock = $value;
    }

    public function isOptimisticLock(): bool
    {
        return $this->optimisticLock;
    }

    public function setVersionProperty(?string $property): void
    {
        $this->versionProperty = $property;
    }

    public function getVersionProperty(): ?string
    {
        return $this->versionProperty;
    }

    /**
     * @param LockMode $mode
     * @param LockWait|null $wait
     */
    public function setLock(string $mode, ?string $wait): void
    {
        $this->lockMode = $mode;
        $this->lockWait = $wait;
    }

    /** @return LockMode|null */
    public function getLockMode(): ?string
    {
        return $this->lockMode;
    }

    /** @return LockWait|null */
    public function getLockWait(): ?string
    {
        return $this->lockWait;
    }

    public function setStream(bool $stream): void
    {
        $this->stream = $stream;
    }

    public function isStream(): bool
    {
        return $this->stream;
    }

    public function setReadOnly(bool $readOnly): void
    {
        $this->readOnly = $readOnly;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /** @param array<string,string> $bindings */
    public function setPrimaryKeyBindings(array $bindings): void
    {
        $this->primaryKeyBindings = $bindings;
    }

    /** @return array<string,string> */
    public function getPrimaryKeyBindings(): array
    {
        return $this->primaryKeyBindings;
    }

    public function setNoIdentity(bool $noIdentity): void
    {
        $this->noIdentity = $noIdentity;
    }

    public function isNoIdentity(): bool
    {
        return $this->noIdentity;
    }

    public function setResultCacheTtl(?int $ttl): void
    {
        $this->resultCacheTtl = $ttl;
    }

    public function getResultCacheTtl(): ?int
    {
        return $this->resultCacheTtl;
    }

    public function setResultCacheRegion(?string $region): void
    {
        $this->resultCacheRegion = $region;
    }

    public function getResultCacheRegion(): ?string
    {
        return $this->resultCacheRegion;
    }

    public function setResultCacheMode(string $mode): void
    {
        $this->resultCacheMode = match ($mode) {
            self::RESULT_CACHE_MODE_NORMAL,
            self::RESULT_CACHE_MODE_GET,
            self::RESULT_CACHE_MODE_PUT,
            self::RESULT_CACHE_MODE_REFRESH => $mode,
            default => throw new \RuntimeException("Unsupported result cache mode: {$mode}"),
        };
    }

    /** @return self::RESULT_CACHE_MODE_* */
    public function getResultCacheMode(): string
    {
        return $this->resultCacheMode;
    }

    public function setResultCacheEvict(bool $value): void
    {
        $this->resultCacheEvict = $value;
    }

    public function isResultCacheEvictEnabled(): bool
    {
        return $this->resultCacheEvict;
    }

    /**
     * @param string[] $regions
     */
    public function setResultCacheEvictRegions(array $regions): void
    {
        $normalized = [];
        foreach ($regions as $region) {
            $name = trim($region);
            if ($name === '') {
                continue;
            }
            $normalized[$name] = true;
        }
        $this->resultCacheEvictRegions = array_keys($normalized);
    }

    /**
     * @return string[]
     */
    public function getResultCacheEvictRegions(): array
    {
        return $this->resultCacheEvictRegions;
    }

    public function setSoftDeleteColumn(?string $column): void
    {
        $this->softDeleteColumn = $column;
    }

    public function getSoftDeleteColumn(): ?string
    {
        return $this->softDeleteColumn;
    }

    public function setWithDeletedParam(?string $param): void
    {
        $this->withDeletedParam = $param;
    }

    public function getWithDeletedParam(): ?string
    {
        return $this->withDeletedParam;
    }

    public function setPolicyScopeParam(?string $param): void
    {
        $this->policyScopeParam = $param;
    }

    public function getPolicyScopeParam(): ?string
    {
        return $this->policyScopeParam;
    }

    public function setTenantScope(?string $column, ?string $param): void
    {
        $this->tenantColumn = $column;
        $this->tenantParam = $param;
    }

    public function getTenantColumn(): ?string
    {
        return $this->tenantColumn;
    }

    public function getTenantParam(): ?string
    {
        return $this->tenantParam;
    }

    /**
     * @param string[] $filters
     */
    public function setGlobalFilters(array $filters): void
    {
        $this->globalFilters = $filters;
    }

    /**
     * @return string[]
     */
    public function getGlobalFilters(): array
    {
        return $this->globalFilters;
    }

    /**
     * @param string[] $params
     */
    public function setGlobalFilterParams(array $params): void
    {
        $this->globalFilterParams = $params;
    }

    /**
     * @return string[]
     */
    public function getGlobalFilterParams(): array
    {
        return $this->globalFilterParams;
    }

    /** @param array<string, string> $values */
    public function setInsertPolicyValues(array $values): void
    {
        $this->insertPolicyValues = $values;
    }

    /** @return array<string, string> */
    public function getInsertPolicyValues(): array
    {
        return $this->insertPolicyValues;
    }

    /**
     * @param string[] $assignments
     */
    public function setAuditUpdateAssignments(array $assignments): void
    {
        $this->auditUpdateAssignments = $assignments;
    }

    /**
     * @return string[]
     */
    public function getAuditUpdateAssignments(): array
    {
        return $this->auditUpdateAssignments;
    }

    /**
     * @param string[] $params
     */
    public function setAuditBindParams(array $params): void
    {
        $this->auditBindParams = $params;
    }

    /**
     * @return string[]
     */
    public function getAuditBindParams(): array
    {
        return $this->auditBindParams;
    }

    public function setBulkParam(?string $bulkParam): void
    {
        $this->bulkParam = $bulkParam;
    }

    public function getBulkParam(): ?string
    {
        return $this->bulkParam;
    }

    public function isBulk(): bool
    {
        return $this->bulkParam !== null;
    }

    /**
     * @param string[] $conflictColumns
     * @param string[] $updateColumns
     */
    public function setUpsert(?string $dialect, array $conflictColumns = [], array $updateColumns = []): void
    {
        $this->upsertDialect = $dialect;
        $this->upsertConflictColumns = $conflictColumns;
        $this->upsertUpdateColumns = $updateColumns;
    }

    public function getUpsertDialect(): ?string
    {
        return $this->upsertDialect;
    }

    /**
     * @return string[]
     */
    public function getUpsertConflictColumns(): array
    {
        return $this->upsertConflictColumns;
    }

    /**
     * @return string[]
     */
    public function getUpsertUpdateColumns(): array
    {
        return $this->upsertUpdateColumns;
    }

    /**
     * @param string[] $params
     */
    public function setTestParams(array $params): void
    {
        $this->testParams = $params;
    }

    /**
     * @return string[]
     */
    public function getTestParams(): array
    {
        return $this->testParams;
    }

    /** @param array<string, array<string, ?string>> $collections */
    public function setForeachCollections(array $collections): void
    {
        $this->foreachCollections = $collections;
    }

    /** @return list<string> */
    public function getForeachCollections(): array
    {
        return array_keys($this->foreachCollections);
    }

    /** @return array<string, ?string> Bound item path => member name, or null for a whole item. */
    public function getForeachItemBindings(string $collection): array
    {
        return $this->foreachCollections[$collection] ?? [];
    }

    /**
     * @param string[] $names
     */
    public function setBindNames(array $names): void
    {
        $this->bindNames = $names;
    }

    /**
     * @return string[]
     */
    public function getBindNames(): array
    {
        return $this->bindNames;
    }

    /**
     * @param string[] $names
     */
    public function setBindParams(array $names): void
    {
        $this->bindParams = $names;
    }

    /**
     * @return string[]
     */
    public function getBindParams(): array
    {
        return $this->bindParams;
    }

    /**
     * @param string[] $names
     */
    public function setParamOrder(array $names): void
    {
        $this->paramOrder = $names;
    }

    /** @return string[] */
    public function getParamOrder(): array
    {
        $order = $this->paramOrder;
        if ($order !== null) {
            return $order;
        }
        $ordered = [];
        $selectKey = $this->getSelectKey();
        $names = [
            ...$this->getParamNames(),
            ...$this->getTextParams(),
            ...$this->getTestParams(),
            ...$this->getForeachCollections(),
            ...$this->getBindParams(),
            $this->getBulkParam(),
            $this->getTenantParam(),
            ...$this->getAuditBindParams(),
            $this->getWithDeletedParam(),
            $this->getPolicyScopeParam(),
            ...($selectKey?->getParams() ?? []),
            ...($selectKey?->getTextParams() ?? []),
            $selectKey?->getKeyFromParam(),
        ];
        foreach ($names as $name) {
            if ($name === null) {
                continue;
            }
            $ordered[explode('.', $name, 2)[0]] = true;
        }
        return array_keys($ordered);
    }

    /**
     * @param string[] $params
     */
    public function setTextParams(array $params): void
    {
        $this->textParams = $params;
    }

    /**
     * @return string[]
     */
    public function getTextParams(): array
    {
        return $this->textParams;
    }

    public function setTextSubstitution(?string $mode): void
    {
        $this->textSubstitution = $mode;
    }

    public function getTextSubstitution(): ?string
    {
        return $this->textSubstitution;
    }

    public function setProfile(?string $profile): void
    {
        $this->profile = $profile;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function setReturnType(?string $type, bool $allowsNull): void
    {
        $this->returnType = $type;
        $this->returnAllowsNull = $allowsNull;
    }

    public function getReturnType(): ?string
    {
        return $this->returnType;
    }

    public function returnAllowsNull(): bool
    {
        return $this->returnAllowsNull;
    }

    public function setSelectResultType(?string $type): void
    {
        $this->selectResultType = $type;
    }

    public function getSelectResultType(): ?string
    {
        return $this->selectResultType;
    }

    /** @return ParamIr[] */
    public function getParams(): array
    {
        return $this->params;
    }

    /** @return string[] */
    public function getParamNames(): array
    {
        $names = [];
        foreach ($this->params as $param) {
            $names[$param->getName()] = true;
        }
        return array_keys($names);
    }
}
