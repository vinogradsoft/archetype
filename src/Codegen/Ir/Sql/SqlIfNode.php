<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlIfNode implements SqlNode
{
    /**
     * @param SqlNode[] $children
     */
    public function __construct(
        private readonly SqlTestExpr $test,
        private readonly array $children
    ) {}

    public function getTest(): SqlTestExpr
    {
        return $this->test;
    }

    /**
     * @return SqlNode[]
     */
    public function getChildren(): array
    {
        return $this->children;
    }
}
