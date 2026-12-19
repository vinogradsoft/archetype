<?php
declare(strict_types=1);

namespace Archetype\Schema\Ir;

final class TableSchemaIr
{
    /** @var ColumnSchemaIr[] */
    private array $columns = [];

    /** @var list<string> */
    private array $primaryKey = [];

    /** @var array<string, IndexSchemaIr> */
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
        $columns = $index->getColumns();
        $name = $index->getName() ?? (($index->isUnique() ? 'uidx_' : 'idx_') . $this->name . '_' . implode('_', $columns));
        if (isset($this->indexes[$name])) {
            throw new \RuntimeException("Duplicate index '{$name}' in table '{$this->name}'");
        }
        $seen = [];
        foreach ($columns as $column) {
            if (!isset($this->columnIndex[$column])) {
                throw new \RuntimeException("Unknown column '{$column}' in index '{$name}'");
            }
            if (isset($seen[$column])) {
                throw new \RuntimeException("Duplicate column '{$column}' in index '{$name}'");
            }
            $seen[$column] = true;
        }
        $this->indexes[$name] = $index;
    }

    /**
     * @return array<string, IndexSchemaIr> Indexed by the resolved database name.
     */
    public function getIndexes(): array
    {
        return $this->indexes;
    }
}
