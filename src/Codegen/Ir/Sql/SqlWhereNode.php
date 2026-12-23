<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlWhereNode implements SqlNode
{
    /** @var SqlNode[] */
    private readonly array $children;

    /**
     * @param SqlNode[] $children
     */
    public function __construct(array $children)
    {
        $this->children = $children;
    }

    /**
     * @return SqlNode[]
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /** @param SqlNode[] $children */
    public function withChildren(array $children): self
    {
        return new self($children);
    }
}
