<?php
declare(strict_types=1);

namespace Archetype\Schema;

use Archetype\Database\PdoClient;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 */
final class SchemaExporter
{
    private const array PG_FK_ACTIONS = [
        'a' => 'NO ACTION',
        'r' => 'RESTRICT',
        'c' => 'CASCADE',
        'n' => 'SET NULL',
        'd' => 'SET DEFAULT',
    ];

    /** @return Snapshot */
    public function export(PdoClient $client, ?string $schema = null): array
    {
        $driver = $client->driverName();
        if ($driver !== 'pgsql' && $driver !== 'mysql') {
            throw new \RuntimeException('Unsupported driver for schema export: ' . ($driver ?? 'unknown'));
        }

        $postgres = $driver === 'pgsql';
        if ($schema === null || $schema === '') {
            $query = $postgres ? 'select current_schema() as selected_name' : 'select database() as selected_name';
            $schema = (string)($client->select($query)[0]['selected_name'] ?? '');
            if ($schema === '') {
                throw new \RuntimeException('No schema selected. Provide --schema or select a database schema.');
            }
        }

        $tables = [];
        foreach ($this->tableNames($client, $schema) as $table) {
            $tables[$table] = [
                'columns' => $this->columns($client, $schema, $table, $postgres),
                'primaryKey' => $this->primaryKey($client, $schema, $table),
                'foreignKeys' => $postgres
                    ? $this->pgForeignKeys($client, $schema, $table)
                    : $this->myForeignKeys($client, $schema, $table),
                'indexes' => $postgres
                    ? $this->pgIndexes($client, $schema, $table)
                    : $this->myIndexes($client, $schema, $table),
            ];
        }
        return ['driver' => $driver, 'schema' => $schema, 'tables' => $tables];
    }

    /** @return string[] */
    private function tableNames(PdoClient $client, string $schema): array
    {
        $rows = $client->select(
            'select table_name as table_name from information_schema.tables ' .
            'where table_schema = :schema and table_type = :type order by table_name',
            ['schema' => $schema, 'type' => 'BASE TABLE']
        );
        return $this->pluck($rows, 'table_name');
    }

    /** @return array<string,ColumnDefinition> */
    private function columns(PdoClient $client, string $schema, string $table, bool $postgres): array
    {
        $sql = $postgres
            ? 'select c.column_name, pg_catalog.format_type(a.atttypid, a.atttypmod) as column_type, ' .
              'c.is_nullable, c.column_default from information_schema.columns c ' .
              'join pg_catalog.pg_namespace n on n.nspname = c.table_schema ' .
              'join pg_catalog.pg_class t on t.relnamespace = n.oid and t.relname = c.table_name ' .
              'join pg_catalog.pg_attribute a on a.attrelid = t.oid and a.attnum = c.ordinal_position ' .
              'where c.table_schema = :schema and c.table_name = :table order by c.ordinal_position'
            : 'select column_name as column_name, column_type as column_type, ' .
              'is_nullable as is_nullable, ' .
              // MariaDB quotes string defaults. Its unquoted NULL represents SQL NULL.
              "case when version() like '%MariaDB%' and column_default = 'NULL' then null " .
              'else column_default end as column_default from information_schema.columns ' .
              'where table_schema = :schema and table_name = :table order by ordinal_position';

        $columns = [];
        foreach ($client->select($sql, ['schema' => $schema, 'table' => $table]) as $row) {
            $columns[(string)$row['column_name']] = [
                'type' => (string)$row['column_type'],
                'nullable' => $row['is_nullable'] === 'YES',
                'default' => $row['column_default'],
            ];
        }
        return $columns;
    }

    /** @return string[] */
    private function primaryKey(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select kcu.column_name as column_name from information_schema.table_constraints tc ' .
            'join information_schema.key_column_usage kcu on tc.constraint_name = kcu.constraint_name ' .
            'and tc.table_schema = kcu.table_schema and tc.table_name = kcu.table_name ' .
            'where tc.constraint_type = :type and tc.table_schema = :schema and tc.table_name = :table ' .
            'order by kcu.ordinal_position',
            ['type' => 'PRIMARY KEY', 'schema' => $schema, 'table' => $table]
        );
        return $this->pluck($rows, 'column_name');
    }

    /** @return array<string,ForeignKeyDefinition> */
    private function pgForeignKeys(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            // Pair columns by their position in the constraint, including references to unique indexes.
            'select fk.conname as constraint_name, col.attname as column_name, ' .
            'parent.relname as foreign_table_name, ref.attname as foreign_column_name, ' .
            'fk.confupdtype as update_rule, fk.confdeltype as delete_rule ' .
            'from pg_catalog.pg_constraint fk ' .
            'join pg_catalog.pg_class child on child.oid = fk.conrelid ' .
            'join pg_catalog.pg_namespace ns on ns.oid = child.relnamespace ' .
            'join pg_catalog.pg_class parent on parent.oid = fk.confrelid ' .
            'cross join lateral unnest(fk.conkey, fk.confkey) with ordinality as k(local_num, ref_num, pos) ' .
            'join pg_catalog.pg_attribute col on col.attrelid = child.oid and col.attnum = k.local_num ' .
            'join pg_catalog.pg_attribute ref on ref.attrelid = parent.oid and ref.attnum = k.ref_num ' .
            "where fk.contype = 'f' and ns.nspname = :schema and child.relname = :table " .
            'order by fk.conname, k.pos',
            ['schema' => $schema, 'table' => $table]
        );
        foreach ($rows as $i => $row) {
            $rows[$i]['update_rule'] = self::PG_FK_ACTIONS[$row['update_rule']];
            $rows[$i]['delete_rule'] = self::PG_FK_ACTIONS[$row['delete_rule']];
        }
        return $this->groupForeignKeys($rows);
    }

    /** @return array<string,ForeignKeyDefinition> */
    private function myForeignKeys(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select kcu.constraint_name as constraint_name, kcu.column_name as column_name, ' .
            'kcu.referenced_table_name as foreign_table_name, kcu.referenced_column_name as foreign_column_name, ' .
            'rc.update_rule as update_rule, rc.delete_rule as delete_rule ' .
            'from information_schema.key_column_usage kcu ' .
            'join information_schema.referential_constraints rc on kcu.constraint_name = rc.constraint_name ' .
            'and kcu.constraint_schema = rc.constraint_schema and kcu.table_name = rc.table_name ' .
            'where kcu.table_schema = :schema and kcu.table_name = :table and kcu.referenced_table_name is not null ' .
            'order by kcu.constraint_name, kcu.ordinal_position',
            ['schema' => $schema, 'table' => $table]
        );
        return $this->groupForeignKeys($rows);
    }

    /** @return array<string,IndexDefinition> */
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

    /** @return array<string,IndexDefinition> */
    private function myIndexes(PdoClient $client, string $schema, string $table): array
    {
        $rows = $client->select(
            'select index_name as index_name, (non_unique = 0) as is_unique, column_name as column_name ' .
            'from information_schema.statistics ' .
            'where table_schema = :schema and table_name = :table and index_name <> :pk ' .
            'order by index_name, seq_in_index',
            ['schema' => $schema, 'table' => $table, 'pk' => 'PRIMARY']
        );
        return $this->groupIndexes($rows);
    }

    /** @param array<int,array<string,mixed>> $rows
     *  @return array<string,IndexDefinition>
     */
    private function groupIndexes(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $name = (string)$row['index_name'];
            if (!isset($out[$name])) {
                $out[$name] = [
                    'columns' => [],
                    'unique' => (bool)$row['is_unique'],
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
     *  @return array<string,ForeignKeyDefinition>
     */
    private function groupForeignKeys(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $name = (string)$row['constraint_name'];
            if (!isset($out[$name])) {
                $out[$name] = [
                    'columns' => [],
                    'refTable' => (string)$row['foreign_table_name'],
                    'refColumns' => [],
                    'onUpdate' => isset($row['update_rule']) ? (string)$row['update_rule'] : null,
                    'onDelete' => isset($row['delete_rule']) ? (string)$row['delete_rule'] : null,
                ];
            }
            $out[$name]['columns'][] = (string)$row['column_name'];
            $out[$name]['refColumns'][] = (string)$row['foreign_column_name'];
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
            if (!isset($row[$key])) {
                throw new \RuntimeException("Expected '{$key}' in schema metadata.");
            }
            $out[] = (string)$row[$key];
        }
        return $out;
    }
}
