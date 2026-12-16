<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

final class SqlTestExpr
{
    /**
     * @param string[] $params
     */
    public function __construct(
        private readonly string $php,
        private readonly array $params,
        private readonly bool $directParam
    ) {}

    public function getDirectParam(): ?string
    {
        return $this->directParam ? $this->params[0] : null;
    }

    public function getPhp(): string
    {
        return $this->php;
    }

    /**
     * @return string[]
     */
    public function getParams(): array
    {
        return $this->params;
    }
}
