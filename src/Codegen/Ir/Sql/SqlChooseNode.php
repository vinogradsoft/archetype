<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlChooseNode implements SqlNode
{
    /** @var SqlWhenNode[] */
    private readonly array $whens;
    /** @var SqlNode[]|null */
    private readonly ?array $otherwise;

    /**
     * @param SqlWhenNode[] $whens
     * @param SqlNode[]|null $otherwise
     */
    public function __construct(array $whens, ?array $otherwise)
    {
        $this->whens = $whens;
        $this->otherwise = $otherwise;
    }

    /**
     * @return SqlWhenNode[]
     */
    public function getWhens(): array
    {
        return $this->whens;
    }

    /**
     * @return SqlNode[]|null
     */
    public function getOtherwise(): ?array
    {
        return $this->otherwise;
    }
}
