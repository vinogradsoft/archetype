<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class WriteMapIr
{
    use SealableIr;

    /** @var array<string, WriteFieldIr> */
    private array $fields = [];
    /** @var array<string, WriteEmbeddableIr> */
    private array $embeddables = [];

    public function __construct(
        private readonly string $id,
        private readonly string $type,
        private readonly ?string $propertyMapId
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getPropertyMapId(): ?string
    {
        return $this->propertyMapId;
    }

    public function addField(WriteFieldIr $field): void
    {
        $this->assertMutable();
        $property = $field->getProperty();
        if (isset($this->fields[$property]) || isset($this->embeddables[$property])) {
            throw new DuplicateDeclarationException('writeMap', 'property', $property);
        }
        $this->fields[$property] = $field;
    }

    public function addEmbeddable(WriteEmbeddableIr $embeddable): void
    {
        $this->assertMutable();
        $property = $embeddable->getProperty();
        if (isset($this->fields[$property]) || isset($this->embeddables[$property])) {
            throw new DuplicateDeclarationException('writeMap', 'property', $property);
        }
        $this->embeddables[$property] = $embeddable;
    }

    /**
     * @return array<string, WriteFieldIr>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @return array<string, WriteEmbeddableIr>
     */
    public function getEmbeddables(): array
    {
        return $this->embeddables;
    }
}
