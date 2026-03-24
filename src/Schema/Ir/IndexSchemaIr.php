<?php
declare(strict_types=1);

namespace Archetype\Schema\Ir;

final class IndexSchemaIr
{
    /**
     * @param list<string> $columns
     */
    public function __construct(
        private readonly array $columns,
        private readonly bool $unique = false,
        private readonly ?string $name = null,
    ) {
        if ($columns === []) {
            throw new \RuntimeException('Index must have at least one column');
        }
    }

    /**
     * @return list<string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function isUnique(): bool
    {
        return $this->unique;
    }

    public function getName(): ?string
    {
        return $this->name;
    }
}
