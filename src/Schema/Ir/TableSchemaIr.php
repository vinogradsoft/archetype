<?php
declare(strict_types=1);

namespace Archetype\Schema\Ir;

final class TableSchemaIr
{
    /** @var ColumnSchemaIr[] */
    private array $columns = [];

    /** @var list<string> */
    private array $primaryKey = [];

    /** @var IndexSchemaIr[] */
    private array $indexes = [];

    /** @var array<string, bool> */
    private array $columnIndex = [];

    public function __construct(
        private readonly string $name,
    ) {
        if ($name === '') {
            throw new \RuntimeException('Table name must be non-empty');
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function addColumn(ColumnSchemaIr $column): void
    {
        $colName = $column->getName();
        if (isset($this->columnIndex[$colName])) {
            throw new \RuntimeException("Duplicate column '{$colName}' in table '{$this->name}'");
        }
        $this->columnIndex[$colName] = true;
        $this->columns[] = $column;
    }

    /**
     * @return ColumnSchemaIr[]
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * @param list<string> $columns
     */
    public function setPrimaryKey(array $columns): void
    {
        $this->primaryKey = $columns;
    }

    /**
     * @return list<string>
     */
    public function getPrimaryKey(): array
    {
        return $this->primaryKey;
    }

    public function addIndex(IndexSchemaIr $index): void
    {
        $this->indexes[] = $index;
    }

    /**
     * @return IndexSchemaIr[]
     */
    public function getIndexes(): array
    {
        return $this->indexes;
    }
}
