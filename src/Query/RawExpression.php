<?php
declare(strict_types=1);

namespace Archetype\Query;

final class RawExpression implements BindableQuery
{
    /** @param array<string, mixed> $bind */
    public function __construct(
        private readonly string $sql,
        private readonly array $bind = [],
    ) {}

    public function __toString(): string
    {
        return $this->sql;
    }

    /** @return array<string, mixed> */
    public function getBindParams(): array
    {
        return $this->bind;
    }
}
