<?php
declare(strict_types=1);

namespace Archetype\Schema\Ir;

final class MapperSchemaIr
{
    /** @var TableSchemaIr[] */
    private array $tables = [];

    /** @var array<string, bool> */
    private array $tableIndex = [];

    public function addTable(TableSchemaIr $table): void
    {
        $name = $table->getName();
        if (isset($this->tableIndex[$name])) {
            throw new \RuntimeException("Duplicate table '{$name}' in mapper schema");
        }
        $this->tableIndex[$name] = true;
        $this->tables[] = $table;
    }

    /**
     * @return TableSchemaIr[]
     */
    public function getTables(): array
    {
        return $this->tables;
    }

    public function isEmpty(): bool
    {
        return $this->tables === [];
    }
}
