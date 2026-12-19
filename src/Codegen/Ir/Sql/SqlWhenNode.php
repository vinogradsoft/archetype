<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlWhenNode
{
    /**
     * @param SqlNode[] $children
     */
    public function __construct(
        private readonly SqlExpression $test,
        private readonly array $children
    ) {}

    public function getTest(): SqlExpression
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
