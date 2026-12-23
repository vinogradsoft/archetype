<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlForeachNode implements SqlNode
{
    /** @var SqlNode[] */
    private readonly array $children;

    /**
     * @param SqlNode[] $children
     */
    public function __construct(
        private readonly string $collection,
        private readonly string $item,
        private readonly ?string $index,
        private readonly ?string $open,
        private readonly ?string $close,
        private readonly ?string $separator,
        private readonly string $emptyMode,
        private readonly ?SqlTextNode $emptySql,
        array $children,
        public readonly int $scope = 0,
    ) {
        $this->children = $children;
    }

    public function getCollection(): string
    {
        return $this->collection;
    }

    public function getItem(): string
    {
        return $this->item;
    }

    public function getIndex(): ?string
    {
        return $this->index;
    }

    public function getOpen(): ?string
    {
        return $this->open;
    }

    public function getClose(): ?string
    {
        return $this->close;
    }

    public function getSeparator(): ?string
    {
        return $this->separator;
    }

    public function getEmptyMode(): string
    {
        return $this->emptyMode;
    }

    public function getEmptySql(): ?SqlTextNode
    {
        return $this->emptySql;
    }

    /**
     * @return SqlNode[]
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /** @param SqlNode[] $children */
    public function withBody(array $children, ?SqlTextNode $emptySql, int $scope): self
    {
        return new self(
            $this->collection, $this->item, $this->index, $this->open, $this->close, $this->separator,
            $this->emptyMode, $emptySql, $children, $scope,
        );
    }
}
