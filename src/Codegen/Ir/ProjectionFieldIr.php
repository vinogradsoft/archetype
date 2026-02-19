<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class ProjectionFieldIr
{
    public function __construct(
        private readonly string $name,
        private readonly string $column
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getColumn(): string
    {
        return $this->column;
    }
}
