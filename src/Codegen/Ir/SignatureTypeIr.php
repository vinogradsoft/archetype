<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** Type visible inside the method. A missing declaration has no name. */
final readonly class SignatureTypeIr
{
    public function __construct(
        public ?string $name,
        public bool $allowsNull,
        public bool $builtin,
    ) {}

    public function className(): ?string
    {
        return $this->builtin ? null : $this->name;
    }

    public function isObject(): bool
    {
        return $this->name !== null && (!$this->builtin || $this->name === 'object');
    }

    public function acceptsScalarBinding(): bool
    {
        return $this->name === null
            || ($this->builtin && in_array($this->name, ['int', 'float', 'string', 'bool', 'null'], true));
    }

    public function acceptsCollection(): bool
    {
        return $this->name === null || ($this->builtin && in_array($this->name, ['array', 'iterable'], true));
    }
}
