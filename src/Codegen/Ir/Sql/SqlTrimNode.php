<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlTrimNode implements SqlNode
{
    /** @var SqlNode[] */
    private readonly array $children;
    /** @var string[] */
    private readonly array $prefixOverrides;
    /** @var string[] */
    private readonly array $suffixOverrides;

    /**
     * @param SqlNode[] $children
     * @param string[] $prefixOverrides
     * @param string[] $suffixOverrides
     */
    public function __construct(
        array $children,
        private readonly ?string $prefix,
        private readonly ?string $suffix,
        array $prefixOverrides,
        array $suffixOverrides
    ) {
        $this->children = $children;
        $this->prefixOverrides = $prefixOverrides;
        $this->suffixOverrides = $suffixOverrides;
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
        return new self($children, $this->prefix, $this->suffix, $this->prefixOverrides, $this->suffixOverrides);
    }

    public function getPrefix(): ?string
    {
        return $this->prefix;
    }

    public function getSuffix(): ?string
    {
        return $this->suffix;
    }

    /**
     * @return string[]
     */
    public function getPrefixOverrides(): array
    {
        return $this->prefixOverrides;
    }

    /**
     * @return string[]
     */
    public function getSuffixOverrides(): array
    {
        return $this->suffixOverrides;
    }
}
