<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class ResultMapIr
{
    use CacheUsage;
    use SealableIr;

    public const string ID_STRATEGY_ASSIGNED = 'assigned';
    public const string ID_STRATEGY_GENERATED = 'generated';
    public const string PERSIST_MISSING_ID_ERROR = 'error';
    public const string PERSIST_MISSING_ID_INSERT = 'insert';
    public const string DISCRIMINATOR_DEFAULT_ERROR = 'error';
    public const string DISCRIMINATOR_DEFAULT_BASE = 'base';

    /** @var list<FieldMapIr> */
    private array $fields = [];
    /** @var array<string, string> ID property => column in canonical property order across mappers. */
    private array $idColumns = [];
    /** @var RelationMapIr[] */
    private array $associations = [];
    /** @var RelationMapIr[] */
    private array $collections = [];
    /** @var EmbeddableRefIr[] */
    private array $embeddables = [];

    /** @var array<string, FieldMapIr|EmbeddableRefIr|RelationMapIr> */
    private array $propertyIndex = [];

    /** @var array<string, bool> */
    private array $columnIndex = [];
    /** @var string[] */
    private array $constructorArgs = [];
    private ?string $discriminatorColumn = null;
    /** @var array<array-key, string> */
    private array $discriminatorCases = [];
    private string $discriminatorDefault = self::DISCRIMINATOR_DEFAULT_ERROR;
    private ?string $discriminatorRootId = null;
    private ?string $identityType = null;
    private ?string $cacheUsage = null;
    private ?string $cacheRegion = null;

    public function __construct(
        private readonly string $id,
        private readonly string $type,
        private readonly ?string $readAccess = null,
        private readonly ?string $writeAccess = null,
        private readonly ?string $assignAccess = null,
        private readonly ?string $constructorMode = null,
        private readonly string $idStrategy = self::ID_STRATEGY_ASSIGNED,
        private readonly string $persistMissingId = self::PERSIST_MISSING_ID_ERROR,
        private readonly ?string $insertId = null,
        private readonly ?string $updateId = null,
        private readonly ?string $deleteId = null
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    /** @internal Discriminator cases share the root's identity and inherit its cache by default. */
    public function inheritIdentity(self $root): void
    {
        $this->assertMutable();
        $this->discriminatorRootId = $root->id;
        $this->identityType = $root->type;
        if (!$this->hasCache() && $root->hasCache()) {
            $this->setCache($root->cacheUsage, $root->cacheRegion);
        }
    }

    public function getIdentityType(): string
    {
        return $this->identityType ?? $this->type;
    }

    public function setCache(?string $usage, ?string $region): void
    {
        $this->assertMutable();
        if ($usage === null) {
            $this->cacheUsage = null;
            $this->cacheRegion = null;
            return;
        }

        $this->cacheUsage = match ($usage) {
            self::CACHE_USAGE_READ_ONLY,
            self::CACHE_USAGE_NONSTRICT_READ_WRITE,
            self::CACHE_USAGE_READ_WRITE => $usage,
            default => throw new \RuntimeException("Unsupported resultMap cache usage: {$usage}"),
        };
        $this->cacheRegion = $region;
    }

    public function hasCache(): bool
    {
        return $this->cacheUsage !== null;
    }

    public function getCacheUsage(): ?string
    {
        return $this->cacheUsage;
    }

    public function getCacheRegion(): ?string
    {
        return $this->cacheRegion;
    }

    /** @param array<array-key, string> $cases */
    public function setDiscriminator(string $column, array $cases, string $default): void
    {
        $this->assertMutable();
        $this->discriminatorColumn = $column;
        $this->discriminatorCases = $cases;
        $this->discriminatorDefault = $default;
    }

    public function hasDiscriminator(): bool
    {
        return $this->discriminatorColumn !== null;
    }

    public function getDiscriminatorColumn(): ?string
    {
        return $this->discriminatorColumn;
    }

    /** @return array<array-key, string> */
    public function getDiscriminatorCases(): array
    {
        return $this->discriminatorCases;
    }

    public function getDiscriminatorDefault(): string
    {
        return $this->discriminatorDefault;
    }

    public function getDiscriminatorRootId(): ?string
    {
        return $this->discriminatorRootId;
    }

    public function getIdStrategy(): string
    {
        return $this->idStrategy;
    }

    public function getPersistMissingId(): string
    {
        return $this->persistMissingId;
    }

    public function getInsertId(): ?string
    {
        $ids = $this->getInsertIds();
        return $ids[0] ?? null;
    }

    public function getUpdateId(): ?string
    {
        $ids = $this->getUpdateIds();
        return $ids[0] ?? null;
    }

    public function getDeleteId(): ?string
    {
        $ids = $this->getDeleteIds();
        return $ids[0] ?? null;
    }

    /**
     * @return string[]
     */
    public function getInsertIds(): array
    {
        return $this->splitStatementIds($this->insertId);
    }

    /**
     * @return string[]
     */
    public function getUpdateIds(): array
    {
        return $this->splitStatementIds($this->updateId);
    }

    /**
     * @return string[]
     */
    public function getDeleteIds(): array
    {
        return $this->splitStatementIds($this->deleteId);
    }

    /**
     * @return string[]
     */
    private function splitStatementIds(?string $ids): array
    {
        if ($ids === null) {
            return [];
        }
        $parts = array_map('trim', explode(',', $ids));
        $out = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $out[] = $part;
        }
        return $out;
    }

    public function getReadAccess(): ?string
    {
        return $this->readAccess;
    }

    public function getWriteAccess(): ?string
    {
        return $this->writeAccess;
    }

    public function getAssignAccess(): ?string
    {
        return $this->assignAccess;
    }

    public function getConstructorMode(): ?string
    {
        return $this->constructorMode;
    }

    /**
     * @param string[] $constructorArgs
     */
    public function setConstructorArgs(array $constructorArgs): void
    {
        $this->assertMutable();
        $this->constructorArgs = $constructorArgs;
    }

    /**
     * @return string[]
     */
    public function getConstructorArgs(): array
    {
        return $this->constructorArgs;
    }

    public function addField(FieldMapIr $field): void
    {
        $this->assertMutable();
        $property = $field->getProperty();
        if (isset($this->propertyIndex[$property])) {
            throw new DuplicateDeclarationException('resultMap', 'property', $property);
        }

        $column = $field->getColumn();
        if (isset($this->columnIndex[$column])) {
            throw new DuplicateDeclarationException('resultMap', 'column', $column);
        }

        $this->propertyIndex[$property] = $field;
        $this->columnIndex[$column] = true;
        $this->fields[] = $field;
        if ($field->getKind() === FieldMapIr::KIND_ID) {
            $this->idColumns[$property] = $column;
            // All mappers sharing a type must encode the same tuple, regardless of declaration order.
            if (count($this->idColumns) > 1) {
                ksort($this->idColumns, SORT_STRING);
            }
        }
    }

    public function addAssociation(RelationMapIr $relation): void
    {
        $this->assertMutable();
        $this->addRelation($relation, $this->associations);
    }

    public function addCollection(RelationMapIr $relation): void
    {
        $this->assertMutable();
        $this->addRelation($relation, $this->collections);
    }

    public function addEmbeddable(EmbeddableRefIr $embeddable): void
    {
        $this->assertMutable();
        $property = $embeddable->getProperty();
        if (isset($this->propertyIndex[$property])) {
            throw new DuplicateDeclarationException('resultMap', 'property', $property);
        }
        $this->propertyIndex[$property] = $embeddable;
        $this->embeddables[] = $embeddable;
    }

    /**
     * @param RelationMapIr[] $target
     */
    private function addRelation(RelationMapIr $relation, array &$target): void
    {
        $property = $relation->getProperty();
        if (isset($this->propertyIndex[$property])) {
            throw new DuplicateDeclarationException('resultMap', 'property', $property);
        }
        $this->propertyIndex[$property] = $relation;
        $target[] = $relation;
    }

    public function findField(string $property): ?FieldMapIr
    {
        $entry = $this->propertyIndex[$property] ?? null;
        return $entry instanceof FieldMapIr ? $entry : null;
    }

    /** @return list<FieldMapIr> */
    public function getFields(): array
    {
        return $this->fields;
    }

    /** @return list<string> */
    public function getIdColumns(): array
    {
        return array_values($this->idColumns);
    }

    /** @return list<string> */
    public function getIdProperties(): array
    {
        return array_keys($this->idColumns);
    }

    public function hasRelations(): bool
    {
        return $this->associations !== [] || $this->collections !== [];
    }

    /** @return RelationMapIr[] */
    public function getAssociations(): array
    {
        return $this->associations;
    }

    /** @return RelationMapIr[] */
    public function getCollections(): array
    {
        return $this->collections;
    }

    /** @return EmbeddableRefIr[] */
    public function getEmbeddables(): array
    {
        return $this->embeddables;
    }

    public function findEmbeddable(string $property): ?EmbeddableRefIr
    {
        $entry = $this->propertyIndex[$property] ?? null;
        return $entry instanceof EmbeddableRefIr ? $entry : null;
    }
}
