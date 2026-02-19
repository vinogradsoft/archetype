<?php
declare(strict_types=1);

namespace Archetype\Schema;

use Archetype\Database\PdoClient;

final class SchemaExporter
{
    /**
     * @return array{driver:string,schema:string,tables:array<string,mixed>}
     */
    public function export(PdoClient $client, ?string $schema = null): array
    {
        $driver = $client->driverName();
        if ($driver === 'pgsql') {
            return $this->exportPg($client, $schema);
        }
        if ($driver === 'mysql') {
            return $this->exportMy($client, $schema);
        }
        throw new \RuntimeException('Unsupported driver for schema export: ' . ($driver ?? 'unknown'));
    }

    private function exportPg(PdoClient $client, ?string $schema): array
    {
        $schema = $schema ?: $this->defaultPgSchema($client);
        $tables = $this->pgTables($client, $schema);
        $export = [];
        foreach ($tables as $table) {
            $export[$table] = [
                'columns' => $this->pgColumns($client, $schema, $table),
                'primaryKey' => $this->pgPrimaryKey($client, $schema, $table),
                'foreignKeys' => $this->pgForeignKeys($client, $schema, $table),
                'indexes' => $this->pgIndexes($client, $schema, $table),
            ];
        }
        return [
            'driver' => 'pgsql',
            'schema' => $schema,
            'tables' => $export,
        ];
    }

    private function exportMy(PdoClient $client, ?string $schema): array
    {
        $schema = $schema ?: $this->defaultMySchema($client);
        $tables = $this->myTables($client, $schema);
        $export = [];
        foreach ($tables as $table) {
            $export[$table] = [
                'columns' => $this->myColumns($client, $schema, $table),
                'primaryKey' => $this->myPrimaryKey($client, $schema, $table),
                'foreignKeys' => $this->myForeignKeys($client, $schema, $table),
                'indexes' => $this->myIndexes($client, $schema, $table),
            ];
        }
        return [
            'driver' => 'mysql',
            'schema' => $schema,
            'tables' => $export,
        ];
    }

    private function defaultPgSchema(PdoClient $client): string
    {
        $row = $client->select('select current_schema() as schema')[0] ?? null;
        $schema = is_array($row) ? (string)($row['schema'] ?? '') : '';
        return $schema !== '' ? $schema : 'public';
    }

    private function defaultMySchema(PdoClient $client): string
    {
        $row = $client->select('select database() as schema')[0] ?? null;
        $schema = is_array($row) ? (string)($row['schema'] ?? '') : '';
        if ($schema === '') {
            throw new \RuntimeException('MySQL schema not selected. Provide --schema or select database.');
        }
        return $schema;
    }

    /** @return string[] */
    private function pgTables(PdoClient $client, string $schema): array
    {
        $rows = $client->select(
            'select table_name from information_schema.tables where table_schema = :schema and table_type = :type order by table_name',
            ['schema' => $schema, 'type' => 'BASE TABLE']
        );
        return $this->pluck($rows, 'table_name');
    }

    /** @return string[] */
    private function myTables(PdoClient $client, string $schema): array
    {
        $rows = $client->select(
            'select table_name from information_schema.tables where table_schema = :schema and table_type = :type order by table_name',
            ['schema' => $schema, 'type' => 'BASE TABLE']
        );
        return $this->pluck($rows, 'table_name');
    }

    /** @return array<string,array{type:string,nullable:bool,default:mixed}> */
    private function pgColumns(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select column_name, data_type, is_nullable, column_default, character_maximum_length, numeric_precision, numeric_scale ' .
            'from information_schema.columns where table_schema = :schema and table_name = :table order by ordinal_position',
            ['schema' => $schema, 'table' => $table]
        );
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['column_name'])) {
                continue;
            }
            $type = $this->formatType($row);
            $out[(string)$row['column_name']] = [
                'type' => $type,
                'nullable' => ((string)($row['is_nullable'] ?? '')) === 'YES',
                'default' => $row['column_default'] ?? null,
            ];
        }
        return $out;
    }

    /** @return array<string,array{type:string,nullable:bool,default:mixed}> */
    private function myColumns(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select column_name, data_type, is_nullable, column_default, character_maximum_length, numeric_precision, numeric_scale ' .
            'from information_schema.columns where table_schema = :schema and table_name = :table order by ordinal_position',
            ['schema' => $schema, 'table' => $table]
        );
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['column_name'])) {
                continue;
            }
            $type = $this->formatType($row);
            $out[(string)$row['column_name']] = [
                'type' => $type,
                'nullable' => ((string)($row['is_nullable'] ?? '')) === 'YES',
                'default' => $row['column_default'] ?? null,
            ];
        }
        return $out;
    }

    /** @return string[] */
    private function pgPrimaryKey(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select kcu.column_name from information_schema.table_constraints tc ' .
            'join information_schema.key_column_usage kcu on tc.constraint_name = kcu.constraint_name ' .
            'and tc.table_schema = kcu.table_schema and tc.table_name = kcu.table_name ' .
            'where tc.constraint_type = :type and tc.table_schema = :schema and tc.table_name = :table ' .
            'order by kcu.ordinal_position',
            ['type' => 'PRIMARY KEY', 'schema' => $schema, 'table' => $table]
        );
        return $this->pluck($rows, 'column_name');
    }

    /** @return string[] */
    private function myPrimaryKey(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select column_name from information_schema.statistics ' .
            'where table_schema = :schema and table_name = :table and index_name = :index order by seq_in_index',
            ['schema' => $schema, 'table' => $table, 'index' => 'PRIMARY']
        );
        return $this->pluck($rows, 'column_name');
    }

    /** @return array<string,array{columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}> */
    private function pgForeignKeys(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select kcu.constraint_name, kcu.column_name, ccu.table_name as foreign_table_name, ' .
            'ccu.column_name as foreign_column_name, rc.update_rule, rc.delete_rule ' .
            'from information_schema.table_constraints tc ' .
            'join information_schema.key_column_usage kcu on tc.constraint_name = kcu.constraint_name ' .
            'and tc.table_schema = kcu.table_schema and tc.table_name = kcu.table_name ' .
            'join information_schema.referential_constraints rc on tc.constraint_name = rc.constraint_name ' .
            'and tc.constraint_schema = rc.constraint_schema ' .
            'join information_schema.constraint_column_usage ccu on rc.unique_constraint_name = ccu.constraint_name ' .
            'and rc.unique_constraint_schema = ccu.constraint_schema ' .
            'where tc.constraint_type = :type and tc.table_schema = :schema and tc.table_name = :table ' .
            'order by kcu.ordinal_position',
            ['type' => 'FOREIGN KEY', 'schema' => $schema, 'table' => $table]
        );
        return $this->groupForeignKeys($rows);
    }

    /** @return array<string,array{columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}> */
    private function myForeignKeys(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select kcu.constraint_name, kcu.column_name, kcu.referenced_table_name as foreign_table_name, ' .
            'kcu.referenced_column_name as foreign_column_name, rc.update_rule, rc.delete_rule ' .
            'from information_schema.key_column_usage kcu ' .
            'join information_schema.referential_constraints rc on kcu.constraint_name = rc.constraint_name ' .
            'and kcu.constraint_schema = rc.constraint_schema ' .
            'where kcu.table_schema = :schema and kcu.table_name = :table and kcu.referenced_table_name is not null ' .
            'order by kcu.ordinal_position',
            ['schema' => $schema, 'table' => $table]
        );
        return $this->groupForeignKeys($rows);
    }

    /** @return array<string,array{columns:string[],unique:bool}> */
    private function pgIndexes(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select i.relname as index_name, ix.indisunique as is_unique, a.attname as column_name, x.ordinality ' .
            'from pg_class t ' .
            'join pg_namespace ns on ns.oid = t.relnamespace ' .
            'join pg_index ix on t.oid = ix.indrelid ' .
            'join pg_class i on i.oid = ix.indexrelid ' .
            'join lateral unnest(ix.indkey) with ordinality as x(attnum, ordinality) on true ' .
            'join pg_attribute a on a.attrelid = t.oid and a.attnum = x.attnum ' .
            'where ns.nspname = :schema and t.relname = :table and ix.indisprimary = false and a.attnum > 0 ' .
            'order by i.relname, x.ordinality',
            ['schema' => $schema, 'table' => $table]
        );
        return $this->groupIndexes($rows);
    }

    /** @return array<string,array{columns:string[],unique:bool}> */
    private function myIndexes(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select index_name, non_unique, seq_in_index, column_name ' .
            'from information_schema.statistics ' .
            'where table_schema = :schema and table_name = :table and index_name <> :pk ' .
            'order by index_name, seq_in_index',
            ['schema' => $schema, 'table' => $table, 'pk' => 'PRIMARY']
        );
        return $this->groupIndexes($rows);
    }

    /** @param array<int,array<string,mixed>> $rows
     *  @return array<string,array{columns:string[],unique:bool}>
     */
    private function groupIndexes(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['index_name'])) {
                continue;
            }
            $name = (string)$row['index_name'];
            if (!isset($out[$name])) {
                $unique = isset($row['non_unique']) ? ((int)$row['non_unique'] === 0) : (bool)($row['is_unique'] ?? false);
                $out[$name] = [
                    'columns' => [],
                    'unique' => $unique,
                ];
            }
            $col = $row['column_name'] ?? null;
            if ($col !== null && $col !== '') {
                $out[$name]['columns'][] = (string)$col;
            }
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows
     *  @return array<string,array{columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}>
     */
    private function groupForeignKeys(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['constraint_name'])) {
                continue;
            }
            $name = (string)$row['constraint_name'];
            if (!isset($out[$name])) {
                $out[$name] = [
                    'columns' => [],
                    'refTable' => (string)($row['foreign_table_name'] ?? ''),
                    'refColumns' => [],
                    'onUpdate' => isset($row['update_rule']) ? (string)$row['update_rule'] : null,
                    'onDelete' => isset($row['delete_rule']) ? (string)$row['delete_rule'] : null,
                ];
            }
            $out[$name]['columns'][] = (string)($row['column_name'] ?? '');
            $out[$name]['refColumns'][] = (string)($row['foreign_column_name'] ?? '');
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows
     *  @return string[]
     */
    private function pluck(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row[$key])) {
                continue;
            }
            $out[] = (string)$row[$key];
        }
        return $out;
    }

    /** @param array<string,mixed> $row */
    private function formatType(array $row): string
    {
        $type = (string)($row['data_type'] ?? '');
        $len = $row['character_maximum_length'] ?? null;
        $precision = $row['numeric_precision'] ?? null;
        $scale = $row['numeric_scale'] ?? null;
        if ($len !== null && $len !== '') {
            return $type . '(' . $len . ')';
        }
        if ($precision !== null && $precision !== '') {
            if ($scale !== null && $scale !== '') {
                return $type . '(' . $precision . ',' . $scale . ')';
            }
            return $type . '(' . $precision . ')';
        }
        return $type;
    }
}
