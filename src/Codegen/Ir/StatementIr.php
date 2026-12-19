<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

use Archetype\Codegen\Ir\Sql\InputSource;

/**
 * @phpstan-import-type LockMode from SelectOptionsIr
 * @phpstan-import-type LockWait from SelectOptionsIr
 */
final class StatementIr
{
    use SealableIr;

    public const string KIND_SELECT = 'select';
    public const string KIND_INSERT = 'insert';
    public const string KIND_UPDATE = 'update';
    public const string KIND_DELETE = 'delete';

    // Keep existing constant names available to callers constructing statements.
    public const string LOCK_UPDATE = SelectOptionsIr::LOCK_UPDATE;
    public const string LOCK_SHARE = SelectOptionsIr::LOCK_SHARE;
    public const string LOCK_WAIT_NOWAIT = SelectOptionsIr::LOCK_WAIT_NOWAIT;
    public const string LOCK_WAIT_SKIP_LOCKED = SelectOptionsIr::LOCK_WAIT_SKIP_LOCKED;
    public const string RESULT_CACHE_MODE_NORMAL = SelectOptionsIr::RESULT_CACHE_MODE_NORMAL;
    public const string RESULT_CACHE_MODE_GET = SelectOptionsIr::RESULT_CACHE_MODE_GET;
    public const string RESULT_CACHE_MODE_PUT = SelectOptionsIr::RESULT_CACHE_MODE_PUT;
    public const string RESULT_CACHE_MODE_REFRESH = SelectOptionsIr::RESULT_CACHE_MODE_REFRESH;

    /** @var ParamIr[] */
    private array $params = [];

    private ?MethodSignatureIr $methodSignature = null;
    private ?string $writeMapId = null;
    private ?string $writeParam = null;
    private bool $optimisticLock = false;
    private ?string $versionProperty = null;
    /** @var array<string,string> Parameter => property in resultMap ID order. */
    private array $primaryKeyBindings = [];
    private bool $resultCacheEvict = true;
    /** @var string[] */
    private array $resultCacheEvictRegions = [];
    private ?string $tenantColumn = null;
    private ?string $tenantParam = null;
    /** @var array<string, string> Column => SQL expression, in insertion order. */
    private array $insertPolicyValues = [];
    /** @var string[] */
    private array $auditUpdateAssignments = [];
    /** @var string[] */
    private array $auditBindParams = [];
    private ?string $bulkParam = null;
    /** @var array<\Archetype\Codegen\Ir\Sql\SqlNode>|null */
    private ?array $sqlNodes = null;
    /** @var array<int, array<string, InputSource>> Foreach scope => referenced local paths. */
    private array $localInputs = [];
    /** @var string[] */
    private array $testParams = [];
    /** @var array<string, array<string, ?string>> */
    private array $foreachCollections = [];
    /** @var string[] */
    private array $bindNames = [];
    /** @var string[] */
    private array $bindParams = [];
    /** @var string[] */
    private array $textParams = [];
    private ?string $textSubstitution = null;
    private ?string $profile = null;

    /** Its key receiver can be resolved once the method signature is known. */
    public private(set) ?InsertOptionsIr $insert;

    public function __construct(
        private readonly string $kind,
        private readonly string $id,
        private readonly string $sql,
        private readonly string $client = 'default',
        private readonly ?string $resultMapId = null,
        public readonly ?SelectOptionsIr $select = null,
        ?InsertOptionsIr $insert = null,
    ) {
        if (($select !== null && $kind !== self::KIND_SELECT) || ($insert !== null && $kind !== self::KIND_INSERT)) {
            throw new \InvalidArgumentException("Statement options do not match {$kind} '{$id}'");
        }
        $this->insert = $insert;
    }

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

    public function getCriteriaId(): ?string
    {
        return $this->select?->criteriaId;
    }

    public function getProjectionId(): ?string
    {
        return $this->select?->projectionId;
    }

    public function getPaginationId(): ?string
    {
        return $this->select?->paginationId;
    }

    /** @return array{criteria?:string, projection?:string, pagination?:string} Generated class names by role. */
    public function queryModifiers(): array
    {
        $ids = [];
        if ($this->select?->criteriaId !== null) {
            $ids['criteria'] = $this->select->criteriaId;
        }
        if ($this->select?->projectionId !== null) {
            $ids['projection'] = $this->select->projectionId;
        }
        if ($this->select?->paginationId !== null) {
            $ids['pagination'] = $this->select->paginationId;
        }
        return $ids;
    }

    public function hasRuntimeSelectOptions(): bool
    {
        return $this->getWithDeletedParam() !== null || $this->getPolicyScopeParam() !== null
            || $this->getLockMode() !== null || $this->queryModifiers() !== [];
    }

    public function addParam(ParamIr $param): void
    {
        $this->assertMutable();
        $this->params[] = $param;
    }

    public function setSelectKey(SelectKeyIr $selectKey): void
    {
        $this->assertMutable();
        if ($this->kind !== self::KIND_INSERT) {
            throw new \LogicException("selectKey requires an insert in '{$this->id}'");
        }
        $this->insert = ($this->insert ?? new InsertOptionsIr())->withSelectKey($selectKey);
    }

    public function getSelectKey(): ?SelectKeyIr
    {
        return $this->insert?->selectKey;
    }

    public function requiresLastInsertId(): bool
    {
        if ($this->kind !== self::KIND_INSERT || $this->getReturning() !== null) {
            return false;
        }
        if (($key = $this->getSelectKey()) !== null) {
            return $key->getKeyFromParam() === null && $key->getSql() === '';
        }
        $type = $this->getReturnType();
        return $type === 'int' || $type === 'string';
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @param array<int, array<string, InputSource>> $localInputs
     */
    public function setSqlNodes(array $nodes, array $localInputs = []): void
    {
        $this->assertMutable();
        $this->sqlNodes = $nodes;
        $this->localInputs = $localInputs;
    }

    /** @return array<int, array<string, InputSource>> */
    public function getLocalInputs(): array
    {
        return $this->localInputs;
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

    public function getReturning(): ?string
    {
        return $this->insert?->returning;
    }

    public function setWriteMapId(?string $writeMapId): void
    {
        $this->assertMutable();
        $this->writeMapId = $writeMapId;
    }

    public function getWriteMapId(): ?string
    {
        return $this->writeMapId;
    }

    public function setWriteParam(?string $writeParam): void
    {
        $this->assertMutable();
        $this->writeParam = $writeParam;
    }

    public function getWriteParam(): ?string
    {
        return $this->writeParam;
    }

    public function getAssignToParam(): ?string
    {
        return $this->insert?->assignToParam;
    }

    public function setOptimisticLock(bool $value): void
    {
        $this->assertMutable();
        $this->optimisticLock = $value;
    }

    public function isOptimisticLock(): bool
    {
        return $this->optimisticLock;
    }

    public function setVersionProperty(?string $property): void
    {
        $this->assertMutable();
        $this->versionProperty = $property;
    }

    public function getVersionProperty(): ?string
    {
        return $this->versionProperty;
    }

    /** @return LockMode|null */
    public function getLockMode(): ?string
    {
        return $this->select?->lockMode;
    }

    /** @return LockWait|null */
    public function getLockWait(): ?string
    {
        return $this->select?->lockWait;
    }

    public function isStream(): bool
    {
        return $this->select->stream ?? false;
    }

    public function isReadOnly(): bool
    {
        return $this->select->readOnly ?? false;
    }

    /** @param array<string,string> $bindings */
    public function setPrimaryKeyBindings(array $bindings): void
    {
        $this->assertMutable();
        $this->primaryKeyBindings = $bindings;
    }

    /** @return array<string,string> */
    public function getPrimaryKeyBindings(): array
    {
        return $this->primaryKeyBindings;
    }

    public function isNoIdentity(): bool
    {
        return $this->select->noIdentity ?? false;
    }

    public function getResultCacheTtl(): ?int
    {
        return $this->select?->resultCacheTtl;
    }

    public function getResultCacheRegion(): ?string
    {
        return $this->select?->resultCacheRegion;
    }

    /** @return self::RESULT_CACHE_MODE_* */
    public function getResultCacheMode(): string
    {
        return $this->select->resultCacheMode ?? self::RESULT_CACHE_MODE_NORMAL;
    }

    public function setResultCacheEvict(bool $value): void
    {
        $this->assertMutable();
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
        $this->assertMutable();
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

    public function getSoftDeleteColumn(): ?string
    {
        return $this->select?->softDeleteColumn;
    }

    public function getWithDeletedParam(): ?string
    {
        return $this->select?->withDeletedParam;
    }

    public function getPolicyScopeParam(): ?string
    {
        return $this->select?->policyScopeParam;
    }

    public function setTenantScope(?string $column, ?string $param): void
    {
        $this->assertMutable();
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
     * @return string[]
     */
    public function getGlobalFilters(): array
    {
        return $this->select->globalFilters ?? [];
    }

    /**
     * @return string[]
     */
    public function getGlobalFilterParams(): array
    {
        return $this->select->globalFilterParams ?? [];
    }

    /** @param array<string, string> $values */
    public function setInsertPolicyValues(array $values): void
    {
        $this->assertMutable();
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
        $this->assertMutable();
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
        $this->assertMutable();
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
        $this->assertMutable();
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

    public function getUpsertDialect(): ?string
    {
        return $this->insert?->upsertDialect;
    }

    /**
     * @return string[]
     */
    public function getUpsertConflictColumns(): array
    {
        return $this->insert->upsertConflictColumns ?? [];
    }

    /**
     * @return string[]
     */
    public function getUpsertUpdateColumns(): array
    {
        return $this->insert->upsertUpdateColumns ?? [];
    }

    /**
     * @param string[] $params
     */
    public function setTestParams(array $params): void
    {
        $this->assertMutable();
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
        $this->assertMutable();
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
        $this->assertMutable();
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
        $this->assertMutable();
        $this->bindParams = $names;
    }

    /**
     * @return string[]
     */
    public function getBindParams(): array
    {
        return $this->bindParams;
    }

    public function setMethodSignature(MethodSignatureIr $signature): void
    {
        $this->assertMutable();
        $this->methodSignature = $signature;
    }

    public function getMethodSignature(): ?MethodSignatureIr
    {
        return $this->methodSignature;
    }

    /** @return string[] */
    public function getParamOrder(): array
    {
        if ($this->methodSignature !== null) {
            return array_keys($this->methodSignature->parameters);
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
        $this->assertMutable();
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
        $this->assertMutable();
        $this->textSubstitution = $mode;
    }

    public function getTextSubstitution(): ?string
    {
        return $this->textSubstitution;
    }

    public function setProfile(?string $profile): void
    {
        $this->assertMutable();
        $this->profile = $profile;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function getReturnType(): ?string
    {
        return $this->methodSignature !== null ? $this->methodSignature->returnType->name : $this->select?->resultType;
    }

    public function returnAllowsNull(): bool
    {
        return $this->methodSignature->returnType->allowsNull ?? false;
    }

    public function getSelectResultType(): ?string
    {
        return $this->select?->resultType;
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
