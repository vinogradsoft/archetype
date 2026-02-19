<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class MapperIr
{
    /** @var array<string, ResultMapIr> */
    private array $resultMaps = [];

    /** @var array<string, EmbeddableMapIr> */
    private array $embeddableMaps = [];

    /** @var array<string, PropertyMapIr> */
    private array $propertyMaps = [];

    /** @var array<string, WriteMapIr> */
    private array $writeMaps = [];

    /** @var array<string, CriteriaIr> */
    private array $criteria = [];
    /** @var array<string, ProjectionIr> */
    private array $projections = [];
    /** @var array<string, PaginationIr> */
    private array $paginations = [];

    /** @var array<string, array<string, StatementIr>> */
    private array $statements = [];

    private ?string $interfaceFqcn = null;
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

    public function getNamespace(): string
    {
        return $this->namespace;
    }

    public function setInterface(?string $interfaceFqcn): void
    {
        $this->interfaceFqcn = $interfaceFqcn;
    }

    public function getInterface(): ?string
    {
        return $this->interfaceFqcn;
    }

    public function setClassPrefix(?string $classPrefix): void
    {
        $this->classPrefix = $classPrefix;
    }

    public function getClassPrefix(): ?string
    {
        return $this->classPrefix;
    }

    public function setReadAccess(?string $readAccess): void
    {
        $this->readAccess = $readAccess;
    }

    public function getReadAccess(): ?string
    {
        return $this->readAccess;
    }

    public function setWriteAccess(?string $writeAccess): void
    {
        $this->writeAccess = $writeAccess;
    }

    public function getWriteAccess(): ?string
    {
        return $this->writeAccess;
    }

    public function setAssignAccess(?string $assignAccess): void
    {
        $this->assignAccess = $assignAccess;
    }

    public function getAssignAccess(): ?string
    {
        return $this->assignAccess;
    }

    public function setConstructorMode(?string $constructorMode): void
    {
        $this->constructorMode = $constructorMode;
    }

    public function getConstructorMode(): ?string
    {
        return $this->constructorMode;
    }

    public function setProfile(?string $profile): void
    {
        $this->profile = $profile;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function setTextSubstitution(?string $mode): void
    {
        $this->textSubstitution = $mode;
    }

    public function getTextSubstitution(): ?string
    {
        return $this->textSubstitution;
    }

    public function setSoftDeleteColumn(?string $column): void
    {
        $this->softDeleteColumn = $column;
    }

    public function getSoftDeleteColumn(): ?string
    {
        return $this->softDeleteColumn;
    }

    public function setGlobalFilter(?string $filter): void
    {
        $this->globalFilter = $filter;
    }

    public function getGlobalFilter(): ?string
    {
        return $this->globalFilter;
    }

    public function setTenantColumn(?string $column): void
    {
        $this->tenantColumn = $column;
    }

    public function getTenantColumn(): ?string
    {
        return $this->tenantColumn;
    }

    public function setTenantParam(?string $param): void
    {
        $this->tenantParam = $param;
    }

    public function getTenantParam(): ?string
    {
        return $this->tenantParam;
    }

    public function setSecretConverter(?string $converter): void
    {
        $this->secretConverter = $converter;
    }

    public function getSecretConverter(): ?string
    {
        return $this->secretConverter;
    }

    public function setAuditCreatedAtColumn(?string $column): void
    {
        $this->auditCreatedAtColumn = $column;
    }

    public function getAuditCreatedAtColumn(): ?string
    {
        return $this->auditCreatedAtColumn;
    }

    public function setAuditUpdatedAtColumn(?string $column): void
    {
        $this->auditUpdatedAtColumn = $column;
    }

    public function getAuditUpdatedAtColumn(): ?string
    {
        return $this->auditUpdatedAtColumn;
    }

    public function setAuditCreatedByColumn(?string $column): void
    {
        $this->auditCreatedByColumn = $column;
    }

    public function getAuditCreatedByColumn(): ?string
    {
        return $this->auditCreatedByColumn;
    }

    public function setAuditUpdatedByColumn(?string $column): void
    {
        $this->auditUpdatedByColumn = $column;
    }

    public function getAuditUpdatedByColumn(): ?string
    {
        return $this->auditUpdatedByColumn;
    }

    public function setAuditActorParam(?string $param): void
    {
        $this->auditActorParam = $param;
    }

    public function getAuditActorParam(): ?string
    {
        return $this->auditActorParam;
    }

    public function addResultMap(ResultMapIr $map): void
    {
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
        $id = $map->getId();
        if (isset($this->propertyMaps[$id])) {
            throw new \RuntimeException("Duplicate propertyMap id: {$id}");
        }
        $this->propertyMaps[$id] = $map;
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

    /** @return array<string, PaginationIr> */
    public function getPaginationList(): array
    {
        return $this->paginations;
    }

    public function addStatement(StatementIr $statement): void
    {
        $id = $statement->getId();
        $profileKey = $statement->getProfile() ?? '';
        if (!isset($this->statements[$id])) {
            $this->statements[$id] = [];
        }
        if (isset($this->statements[$id][$profileKey])) {
            $profileLabel = $statement->getProfile() ?? 'fallback';
            throw new \RuntimeException("Duplicate statement id: {$id} (profile {$profileLabel})");
        }
        $this->statements[$id][$profileKey] = $statement;
    }

    public function getStatement(string $id): ?StatementIr
    {
        if (!isset($this->statements[$id])) {
            return null;
        }
        return $this->selectStatement($this->statements[$id]);
    }

    /** @return array<string, StatementIr> */
    public function getStatements(): array
    {
        $resolved = [];
        foreach ($this->statements as $id => $variants) {
            $statement = $this->selectStatement($variants);
            if ($statement !== null) {
                $resolved[$id] = $statement;
            }
        }
        return $resolved;
    }

    /**
     * @param array<string, StatementIr> $variants
     */
    private function selectStatement(array $variants): ?StatementIr
    {
        $profile = $this->profile;
        if ($profile !== null) {
            if (isset($variants[$profile])) {
                return $variants[$profile];
            }
            return $variants[''] ?? null;
        }
        if (isset($variants[''])) {
            return $variants[''];
        }
        return null;
    }
}
