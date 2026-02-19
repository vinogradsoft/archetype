<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlTextNode implements SqlNode
{
    /**
     * @param string[] $params
     * @param string[] $textParams
     */
    public function __construct(
        private readonly string $sql,
        private readonly array $params,
        private readonly array $textParams = []
    ) {}

    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * @return string[]
     */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * @return string[]
     */
    public function getTextParams(): array
    {
        return $this->textParams;
    }
}
