<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class PropertyMapFieldIr
{
    public function __construct(
        private readonly string $name,
        private readonly ?string $access,
        private readonly ?string $method,
        private readonly ?string $converter,
        private readonly ?string $cast
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getAccess(): ?string
    {
        return $this->access;
    }

    public function getMethod(): ?string
    {
        return $this->method;
    }

    public function getConverter(): ?string
    {
        return $this->converter;
    }

    public function getCast(): ?string
    {
        return $this->cast;
    }

    public function hasConversion(): bool
    {
        return $this->converter !== null || $this->cast !== null;
    }
}
