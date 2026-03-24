<?php
declare(strict_types=1);

namespace Archetype\Schema;

use Archetype\Schema\Ir\ColumnSchemaIr;
use Archetype\Schema\Ir\IndexSchemaIr;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Schema\Ir\TableSchemaIr;

final class MappingSchemaExtractor
{
    /**
     * @param MapperSchemaIr[] $schemas
     * @return array{driver:string, schema:string, tables:array<string,mixed>}
     */
    public function extract(array $schemas, string $driver = '', string $schema = ''): array
    {
        $tables = [];

        foreach ($schemas as $mapperSchema) {
            foreach ($mapperSchema->getTables() as $tableIr) {
                $name = $tableIr->getName();
                if (isset($tables[$name])) {
                    throw new \RuntimeException("Duplicate table '{$name}' across mapper schemas");
                }
                $tables[$name] = $this->extractTable($tableIr);
            }
        }

        return [
            'driver' => $driver,
            'schema' => $schema,
            'tables' => $tables,
        ];
    }

    /**
     * @return array{columns:array<string,array{type:string,nullable:bool,default:?string}>,primaryKey:list<string>,foreignKeys:array<empty,empty>,indexes:array<string,array{columns:list<string>,unique:bool}>}
     */
    private function extractTable(TableSchemaIr $table): array
    {
        $columns = [];
        foreach ($table->getColumns() as $col) {
            $columns[$col->getName()] = $this->extractColumn($col, $table->getName());
        }

        $indexes = [];
        foreach ($table->getIndexes() as $idx) {
            $idxName = $this->resolveIndexName($idx, $table->getName());
            $indexes[$idxName] = [
                'columns' => $idx->getColumns(),
                'unique' => $idx->isUnique(),
            ];
        }

        return [
            'columns' => $columns,
            'primaryKey' => $table->getPrimaryKey(),
            'foreignKeys' => [],
            'indexes' => $indexes,
        ];
    }

    /**
     * @return array{type:string, nullable:bool, default:?string}
     */
    private function extractColumn(ColumnSchemaIr $col, string $tableName): array
    {
        $nullable = $col->getNullable();
        if ($nullable === null) {
            throw new \RuntimeException(
                "Column '{$col->getName()}' in table '{$tableName}' has unresolved nullable"
            );
        }

        return [
            'type' => $col->getDbType(),
            'nullable' => $nullable,
            'default' => $col->getDefault(),
        ];
    }

    private function resolveIndexName(IndexSchemaIr $index, string $tableName): string
    {
        if ($index->getName() !== null) {
            return $index->getName();
        }

        $prefix = $index->isUnique() ? 'uidx' : 'idx';
        return $prefix . '_' . $tableName . '_' . implode('_', $index->getColumns());
    }
}
