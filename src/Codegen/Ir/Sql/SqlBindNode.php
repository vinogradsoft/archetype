<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlBindNode implements SqlNode
{
    public function __construct(
        private readonly string $name,
        private readonly SqlExpression $expr
    ) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getExpr(): SqlExpression
    {
        return $this->expr;
    }
}
