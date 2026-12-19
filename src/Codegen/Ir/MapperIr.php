<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class MapperIr
{
    use SealableIr;

    /** @var array<string, ResultMapIr> */
    private array $resultMaps = [];

    /** @var array<string, EmbeddableMapIr> */
    private array $embeddableMaps = [];

    /** @var array<string, PropertyMapIr> */
    private array $propertyMaps = [];
    /** @var array<string, string> First declared property map for each PHP type. */
    private array $defaultPropertyMapIds = [];

    /** @var array<string, WriteMapIr> */
    private array $writeMaps = [];

    /** @var array<string, CriteriaIr> */
    private array $criteria = [];
    /** @var array<string, ProjectionIr> */
    private array $projections = [];
    /** @var array<string, PaginationIr> */
    private array $paginations = [];

    /** @var array<string, array<string, StatementIr>> */
    private array $statementVariants = [];

    /** @var array<string, StatementIr>|null Resolved in declaration order for the current profile. */
    private ?array $activeStatements = null;

    private ?InterfaceIr $interface = null;
    private ?string $classPrefix = null;
    private ?string $readAccess = null;
    private ?string $writeAccess = null;
    private ?string $assignAccess = null;
    private ?string $constructorMode = null;
    private ?string $textSubstitution = null;
    private ?string $softDeleteColumn = null;
    private ?string $globalFilter = null;
    private ?string $tenantColumn = null;
    private ?string $tenantParam = null;
    private ?string $secretConverter = null;
    private ?string $auditCreatedAtColumn = null;
    private ?string $auditUpdatedAtColumn = null;
    private ?string $auditCreatedByColumn = null;
    private ?string $auditUpdatedByColumn = null;
    private ?string $auditActorParam = null;
    private ?string $profile = null;

    public function __construct(
        private readonly string $namespace
    ) {}

    /** @internal Freeze every variant, including inactive profiles held by a draft. */
    public function seal(): void
    {
        if ($this->sealed) {
            return;
        }
        foreach ([$this->resultMaps, $this->embeddableMaps, $this->propertyMaps, $this->writeMaps, $this->criteria] as $maps) {
            foreach ($maps as $map) {
                $map->seal();
            }
        }
        foreach ($this->statementVariants as $variants) {
            foreach ($variants as $statement) {
                $statement->seal();
            }
        }
        // A compiled mapping cannot switch profiles. Keep only its selected statements.
        $this->getStatements();
        $this->statementVariants = [];
        $this->sealed = true;
    }

    public function getNamespace(): string
    {
        return $this->namespace;
    }

    public function setInterface(InterfaceIr $interface): void
    {
        $this->assertMutable();
        $this->interface = $interface;
    }

    public function getInterface(): ?InterfaceIr
    {
        return $this->interface;
    }

    public function setClassPrefix(?string $classPrefix): void
    {
        $this->assertMutable();
        $this->classPrefix = $classPrefix;
    }

    public function getClassPrefix(): ?string
    {
        return $this->classPrefix;
    }

    public function setReadAccess(?string $readAccess): void
    {
        $this->assertMutable();
        $this->readAccess = $readAccess;
    }

    public function getReadAccess(): ?string
    {
        return $this->readAccess;
    }

    public function setWriteAccess(?string $writeAccess): void
    {
        $this->assertMutable();
        $this->writeAccess = $writeAccess;
    }

    public function getWriteAccess(): ?string
    {
        return $this->writeAccess;
    }

    public function setAssignAccess(?string $assignAccess): void
    {
        $this->assertMutable();
        $this->assignAccess = $assignAccess;
    }

    public function getAssignAccess(): ?string
    {
        return $this->assignAccess;
    }

    public function setConstructorMode(?string $constructorMode): void
    {
        $this->assertMutable();
        $this->constructorMode = $constructorMode;
    }

    public function getConstructorMode(): ?string
    {
        return $this->constructorMode;
    }

    public function setProfile(?string $profile): void
    {
        $this->assertMutable();
        $this->profile = $profile;
        $this->activeStatements = null;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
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

    public function setSoftDeleteColumn(?string $column): void
    {
        $this->assertMutable();
        $this->softDeleteColumn = $column;
    }

    public function getSoftDeleteColumn(): ?string
    {
        return $this->softDeleteColumn;
    }

    public function setGlobalFilter(?string $filter): void
    {
        $this->assertMutable();
        $this->globalFilter = $filter;
    }

    public function getGlobalFilter(): ?string
    {
        return $this->globalFilter;
    }

    public function setTenantColumn(?string $column): void
    {
        $this->assertMutable();
        $this->tenantColumn = $column;
    }

    public function getTenantColumn(): ?string
    {
        return $this->tenantColumn;
    }

    public function setTenantParam(?string $param): void
    {
        $this->assertMutable();
        $this->tenantParam = $param;
    }

    public function getTenantParam(): ?string
    {
        return $this->tenantParam;
    }

    public function setSecretConverter(?string $converter): void
    {
        $this->assertMutable();
        $this->secretConverter = $converter;
    }

    public function getSecretConverter(): ?string
    {
        return $this->secretConverter;
    }

    public function setAuditCreatedAtColumn(?string $column): void
    {
        $this->assertMutable();
        $this->auditCreatedAtColumn = $column;
    }

    public function getAuditCreatedAtColumn(): ?string
    {
        return $this->auditCreatedAtColumn;
    }

    public function setAuditUpdatedAtColumn(?string $column): void
    {
        $this->assertMutable();
        $this->auditUpdatedAtColumn = $column;
    }

    public function getAuditUpdatedAtColumn(): ?string
    {
        return $this->auditUpdatedAtColumn;
    }

    public function setAuditCreatedByColumn(?string $column): void
    {
        $this->assertMutable();
        $this->auditCreatedByColumn = $column;
    }

    public function getAuditCreatedByColumn(): ?string
    {
        return $this->auditCreatedByColumn;
    }

    public function setAuditUpdatedByColumn(?string $column): void
    {
        $this->assertMutable();
        $this->auditUpdatedByColumn = $column;
    }

    public function getAuditUpdatedByColumn(): ?string
    {
        return $this->auditUpdatedByColumn;
    }

    public function setAuditActorParam(?string $param): void
    {
        $this->assertMutable();
        $this->auditActorParam = $param;
    }

    public function getAuditActorParam(): ?string
    {
        return $this->auditActorParam;
    }

    public function addResultMap(ResultMapIr $map): void
    {
        $this->assertMutable();
        $id = $map->getId();
        if (isset($this->resultMaps[$id])) {
            throw new \RuntimeException("Duplicate resultMap id: {$id}");
        }
        $this->resultMaps[$id] = $map;
    }

    public function getResultMap(string $id): ?ResultMapIr
    {
        return $this->resultMaps[$id] ?? null;
    }

    /** @return array<string, ResultMapIr> */
    public function getResultMaps(): array
    {
        return $this->resultMaps;
    }

    /** Row limits would truncate a collection assembled from this same result set. */
    public function hasJoinedCollection(string $resultMapId): bool
    {
        $pending = [$resultMapId];
        $seen = [];
        while ($pending !== []) {
            $id = array_pop($pending);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $map = $this->getResultMap($id);
            if ($map === null) {
                continue; // The parser reports unknown targets with the relation name.
            }
            foreach ($map->getCollections() as $collection) {
                if ($collection->getResultMapId() !== null) {
                    return true;
                }
            }
            foreach ($map->getAssociations() as $association) {
                $target = $association->getResultMapId();
                if ($target !== null) {
                    $pending[] = $target;
                }
            }
        }
        return false;
    }

    /** The target may be joined inline or selected by a secondary statement. */
    public function relationTarget(RelationMapIr $relation): ?ResultMapIr
    {
        $id = $relation->getResultMapId();
        $select = $relation->getSelectId();
        if ($id === null && $select !== null) {
            $id = $this->getStatement($select)?->getResultMapId();
        }
        return $id === null ? null : $this->getResultMap($id);
    }

    /** @return list<ResultMapIr> The declared target and its explicit discriminator cases. */
    public function relationTargets(RelationMapIr $relation): array
    {
        $target = $this->relationTarget($relation);
        if ($target === null) {
            return [];
        }
        $maps = [$target];
        foreach (array_unique($target->getDiscriminatorCases()) as $id) {
            $maps[] = $this->getResultMap($id) ?? throw new \LogicException("Unknown discriminator case '{$id}'");
        }
        return $maps;
    }

    /** @return list<string> Local column aliases including prefixed embeddable fields. */
    public function resultMapColumns(ResultMapIr $map): array
    {
        $columns = [];
        foreach ($map->getFields() as $field) {
            $columns[] = $field->getColumn();
        }
        foreach ($map->getEmbeddables() as $embeddable) {
            $embeddableMap = $this->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $columns[] = $prefix . $field->getColumn();
            }
        }
        return $columns;
    }

    public function findResultMapByType(string $type): ?ResultMapIr
    {
        $needle = ltrim($type, '\\');
        foreach ($this->resultMaps as $map) {
            if (ltrim($map->getType(), '\\') === $needle) {
                return $map;
            }
        }
        return null;
    }

    public function addEmbeddableMap(EmbeddableMapIr $map): void
    {
        $this->assertMutable();
        $id = $map->getId();
        if (isset($this->embeddableMaps[$id])) {
            throw new \RuntimeException("Duplicate embeddableMap id: {$id}");
        }
        $this->embeddableMaps[$id] = $map;
    }

    public function getEmbeddableMap(string $id): ?EmbeddableMapIr
    {
        return $this->embeddableMaps[$id] ?? null;
    }

    /** @return array<string, EmbeddableMapIr> */
    public function getEmbeddableMaps(): array
    {
        return $this->embeddableMaps;
    }

    public function addPropertyMap(PropertyMapIr $map): void
    {
        $this->assertMutable();
        $id = $map->getId();
        if (isset($this->propertyMaps[$id])) {
            throw new \RuntimeException("Duplicate propertyMap id: {$id}");
        }
        $this->propertyMaps[$id] = $map;
        $this->defaultPropertyMapIds[ltrim($map->getType(), '\\')] ??= $id;
    }

    /** @return array<string, string> */
    public function defaultPropertyMapIds(): array
    {
        return $this->defaultPropertyMapIds;
    }

    public function getPropertyMap(string $id): ?PropertyMapIr
    {
        return $this->propertyMaps[$id] ?? null;
    }

    /** @return array<string, PropertyMapIr> */
    public function getPropertyMaps(): array
    {
        return $this->propertyMaps;
    }

    public function addWriteMap(WriteMapIr $map): void
    {
        $this->assertMutable();
        $id = $map->getId();
        if (isset($this->writeMaps[$id])) {
            throw new \RuntimeException("Duplicate writeMap id: {$id}");
        }
        $this->writeMaps[$id] = $map;
    }

    public function getWriteMap(string $id): ?WriteMapIr
    {
        return $this->writeMaps[$id] ?? null;
    }

    /** @return array<string, WriteMapIr> */
    public function getWriteMaps(): array
    {
        return $this->writeMaps;
    }

    public function addCriteria(CriteriaIr $criteria): void
    {
        $this->assertMutable();
        $id = $criteria->getId();
        if (isset($this->criteria[$id])) {
            throw new \RuntimeException("Duplicate criteria id: {$id}");
        }
        $this->criteria[$id] = $criteria;
    }

    public function getCriteria(string $id): ?CriteriaIr
    {
        return $this->criteria[$id] ?? null;
    }

    /** @return array<string, CriteriaIr> */
    public function getCriteriaList(): array
    {
        return $this->criteria;
    }

    public function addProjection(ProjectionIr $projection): void
    {
        $this->assertMutable();
        $id = $projection->getId();
        if (isset($this->projections[$id])) {
            throw new \RuntimeException("Duplicate projection id: {$id}");
        }
        $this->projections[$id] = $projection;
    }

    public function getProjection(string $id): ?ProjectionIr
    {
        return $this->projections[$id] ?? null;
    }

    /** @return array<string, ProjectionIr> */
    public function getProjectionList(): array
    {
        return $this->projections;
    }

    public function addPagination(PaginationIr $pagination): void
    {
        $this->assertMutable();
        $id = $pagination->getId();
        if (isset($this->paginations[$id])) {
            throw new \RuntimeException("Duplicate pagination id: {$id}");
        }
        $this->paginations[$id] = $pagination;
    }

    public function getPagination(string $id): ?PaginationIr
    {
        return $this->paginations[$id] ?? null;
    }

    public function getCriteriaPage(StatementIr $statement): ?PaginationIr
    {
        $id = $statement->getPaginationId();
        if ($statement->getCriteriaId() === null || $id === null) {
            return null;
        }
        $page = $this->getPagination($id);
        return $page?->getMode() === PaginationIr::MODE_OFFSET ? $page : null;
    }

    /** @return array<string, PaginationIr> */
    public function getPaginationList(): array
    {
        return $this->paginations;
    }

    public function addStatement(StatementIr $statement): void
    {
        $this->assertMutable();
        $id = $statement->getId();
        $profileKey = $statement->getProfile() ?? '';
        if (!isset($this->statementVariants[$id])) {
            $this->statementVariants[$id] = [];
        }
        if (isset($this->statementVariants[$id][$profileKey])) {
            $profileLabel = $statement->getProfile() ?? 'fallback';
            throw new \RuntimeException("Duplicate statement id: {$id} (profile {$profileLabel})");
        }
        $this->statementVariants[$id][$profileKey] = $statement;
        $this->activeStatements = null;
    }

    /** @return array<string, true> Selects whose raw rows are also consumed by relation loaders. */
    public function relationRowSelects(): array
    {
        $ids = [];
        foreach ($this->resultMaps as $map) {
            foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
                $id = $relation->getSelectId();
                if ($id !== null && ($relation->isSelectBatch() || $relation->hasCache())) {
                    $ids[$relation->getSelectBatchId() ?? $id] = true;
                }
            }
        }
        return $ids;
    }

    /** @return list<string> Query regions visible to this mapper and its writes. */
    public function queryCacheRegions(): array
    {
        $regions = [];
        foreach ($this->getStatements() as $statement) {
            $region = $statement->getResultCacheRegion();
            if ($region !== null) {
                $regions[$region] = $region;
            }
        }
        sort($regions, SORT_STRING);
        return $regions;
    }

    public function hasMappedCache(): bool
    {
        foreach ($this->resultMaps as $map) {
            if ($map->hasCache()) {
                return true;
            }
            foreach ($map->getCollections() as $relation) {
                if ($relation->hasCache()) {
                    return true;
                }
            }
        }
        return false;
    }

    public function tracksIdentity(StatementIr $statement): bool
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT || $statement->getReturnType() === 'void'
            || $statement->isReadOnly() || $statement->isNoIdentity()) {
            return false;
        }
        $id = $statement->getResultMapId();
        return $id !== null && isset($this->resultMaps[$id]) && $this->resultMaps[$id]->getIdColumns() !== [];
    }

    public function needsTransactionAccess(): bool
    {
        if ($this->hasMappedCache() || $this->lookupWriteTargets() !== []) {
            return true;
        }
        foreach ($this->getStatements() as $statement) {
            if ($this->tracksIdentity($statement) || $statement->getLockMode() !== null
                || $statement->getSelectKey()?->getKeyParam() !== null
                || $statement->getAssignToParam() !== null) {
                return true;
            }
        }
        foreach ($this->resultMaps as $map) {
            if ($map->getInsertId() !== null || $map->getUpdateId() !== null || $map->getDeleteId() !== null) {
                return true;
            }
            foreach ($map->getCollections() as $relation) {
                if ($relation->getUpdateBatchId() !== null || $relation->getDeleteBatchId() !== null
                    || $relation->getOrphanRemovalByOwnerId() !== null) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Explicit SQL mutations may affect any lookup in this mapper.
     * @return array<string,ResultMapIr> Indexed by identity type.
     */
    public function lookupWriteTargets(): array
    {
        $targets = [];
        $hasWrite = false;
        foreach ($this->getStatements() as $statement) {
            $hasWrite = $hasWrite || $statement->getKind() !== StatementIr::KIND_SELECT;
            if ($statement->getPrimaryKeyBindings() !== []) {
                $map = $this->resultMaps[$statement->getResultMapId()];
                $targets[$map->getIdentityType()] = $map;
            }
        }
        return $hasWrite ? $targets : [];
    }

    /** @return array<string, StatementIr> Selected statements in interface declaration order. */
    public function repositoryStatements(): array
    {
        if ($this->interface === null) {
            return [];
        }
        $statements = [];
        foreach ($this->interface->methods as $name => $_) {
            $statements[$name] = $this->getStatement($name)
                ?? throw new \RuntimeException("Interface method has no statement: {$this->interface->name}::{$name}()");
        }
        return $statements;
    }

    public function getStatement(string $id): ?StatementIr
    {
        if ($this->activeStatements !== null) {
            return $this->activeStatements[$id] ?? null;
        }
        // Drafts check one ID before each addition. Do not resolve the entire mapping here.
        return $this->statementVariants[$id][$this->profile ?? ''] ?? $this->statementVariants[$id][''] ?? null;
    }

    /** @return array<string, StatementIr> */
    public function getStatements(): array
    {
        if ($this->activeStatements !== null) {
            return $this->activeStatements;
        }
        $resolved = [];
        foreach ($this->statementVariants as $id => $_) {
            $statement = $this->getStatement($id);
            if ($statement !== null) {
                $resolved[$id] = $statement;
            }
        }
        return $this->activeStatements = $resolved;
    }
}
