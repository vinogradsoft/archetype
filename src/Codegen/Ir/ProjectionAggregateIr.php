<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class ProjectionAggregateIr
{
    public function __construct(
        private readonly string $name,
        private readonly string $function,
        private readonly string $column
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getFunction(): string
    {
        return $this->function;
    }

    public function getColumn(): string
    {
        return $this->column;
    }
}
