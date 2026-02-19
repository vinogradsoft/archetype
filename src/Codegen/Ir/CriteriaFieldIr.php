<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class CriteriaFieldIr
{
    /**
     * @param string[] $ops
     */
    public function __construct(
        private readonly string $name,
        private readonly string $column,
        private readonly array $ops
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    /** @return string[] */
    public function getOps(): array
    {
        return $this->ops;
    }
}
