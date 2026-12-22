<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class EmbeddableMapIr
{
    use SealableIr;

    /** @var list<FieldMapIr> */
    private array $fields = [];

    /** @var array<string, FieldMapIr> */
    private array $propertyIndex = [];

    /** @var array<string, bool> */
    private array $columnIndex = [];

    /** @var string[] */
    private array $constructorArgs = [];

    public function __construct(
        private readonly string $id,
        private readonly string $type,
        private readonly ?string $readAccess = null,
        private readonly ?string $writeAccess = null,
        private readonly ?string $constructorMode = null,
        private readonly bool $nullIfAll = false,
        private readonly bool $nullIfAny = false
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getReadAccess(): ?string
    {
        return $this->readAccess;
    }

    public function getWriteAccess(): ?string
    {
        return $this->writeAccess;
    }

    public function getConstructorMode(): ?string
    {
        return $this->constructorMode;
    }

    public function isNullIfAll(): bool
    {
        return $this->nullIfAll;
    }

    public function isNullIfAny(): bool
    {
        return $this->nullIfAny;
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
            throw new DuplicateDeclarationException('embeddableMap', 'property', $property);
        }

        $column = $field->getColumn();
        if (isset($this->columnIndex[$column])) {
            throw new DuplicateDeclarationException('embeddableMap', 'column', $column);
        }

        $this->propertyIndex[$property] = $field;
        $this->columnIndex[$column] = true;
        $this->fields[] = $field;
    }

    public function findField(string $property): ?FieldMapIr
    {
        return $this->propertyIndex[$property] ?? null;
    }

    /** @return list<FieldMapIr> */
    public function getFields(): array
    {
        return $this->fields;
    }
}
