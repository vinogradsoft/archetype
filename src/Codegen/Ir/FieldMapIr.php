<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class FieldMapIr
{
    public const string KIND_ID = 'id';
    public const string KIND_RESULT = 'result';

    public function __construct(
        private readonly string $kind,
        private readonly string $property,
        private readonly string $column,
        private readonly ?string $converter = null,
        private readonly ?string $cast = null,
        private readonly ?string $readAccess = null,
        private readonly ?string $writeAccess = null,
        private readonly ?string $getter = null,
        private readonly ?string $setter = null,
        private readonly bool $required = false
    ) {}

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getProperty(): string
    {
        return $this->property;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getConverter(): ?string
    {
        return $this->converter;
    }

    public function getCast(): ?string
    {
        return $this->cast;
    }

    public function getReadAccess(): ?string
    {
        return $this->readAccess;
    }

    public function getWriteAccess(): ?string
    {
        return $this->writeAccess;
    }

    public function getGetter(): ?string
    {
        return $this->getter;
    }

    public function getSetter(): ?string
    {
        return $this->setter;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }
}
