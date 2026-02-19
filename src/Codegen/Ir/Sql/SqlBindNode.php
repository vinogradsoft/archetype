<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlBindNode implements SqlNode
{
    public function __construct(
        private readonly string $name,
        private readonly SqlBindExpr $expr
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getExpr(): SqlBindExpr
    {
        return $this->expr;
    }
}
