<?php
declare(strict_types=1);

namespace Archetype\Schema;

use Archetype\Database\Client;
use Archetype\Database\PdoClient;
use Archetype\Sql\SqlDialect;

/**
 * @internal Shared catalog reads. Explicit result names also work with uppercase MySQL metadata keys.
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 */
final class SchemaMetadata
{
    private static function defaultSchema(string $driver): string
    {
        return match ($driver) {
            'pgsql' => 'current_schema()',
            'mysql' => 'DATABASE()',
            default => throw new \RuntimeException("Unsupported schema driver '{$driver}'."),
        };
    }

    public static function currentSchema(Client $client, string $driver): string
    {
        $query = 'SELECT ' . self::defaultSchema($driver) . ' AS selected_name';
        $name = $client->select($query)[0]['selected_name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new \RuntimeException('No schema selected. Select a schema on the database connection.');
        }
        return $name;
    }

    /** @return array{schema:string, columns:array<string, true>}|null */
    public static function columnNames(Client $client, string $driver, ?string $schema, string $table): ?array
    {
        $rows = self::columns($client, $driver, $schema, $table);
        if ($rows === []) {
            return null;
        }
        $columns = [];
        foreach ($rows as $row) {
            $columns[self::columnKey($driver, (string)$row['column_name'])] = true;
        }
        return ['schema' => (string)$rows[0]['table_schema'], 'columns' => $columns];
    }

    public static function columnKey(string $driver, string $name): string
    {
        return $driver === 'mysql' ? strtolower($name) : $name;
    }

    /** @return array<string,ColumnDefinition> */
    public static function columnDefinitions(PdoClient $client, string $driver, string $schema, string $table): array
    {
        $columns = [];
        $mariaDb = $driver === 'mysql' && $client->providerCapabilities()->dialect === SqlDialect::MariaDb;
        foreach (self::columns($client, $driver, $schema, $table, definitions: true) as $row) {
            $column = (string)$row['column_name'];
            $type = (string)$row['column_type'];
            $default = $row['column_default'];
            if ($driver === 'mysql') {
                $default = MySqlDefault::fromCatalog($default, $type, $row['extra'], $mariaDb, "{$table}.{$column}");
            }
            $columns[$column] = [
                'type' => $type,
                'nullable' => $row['is_nullable'] === 'YES',
                'default' => $default,
            ];
        }
        return $columns;
    }

    /**
     * Only export needs column definitions, ordinal order and PostgreSQL type resolution.
     * @return array<int, array<string, mixed>>
     */
    private static function columns(
        Client $client, string $driver, ?string $schema, string $table, bool $definitions = false,
    ): array {
        $default = self::defaultSchema($driver);
        $select = 'SELECT c.table_schema AS table_schema, c.column_name AS column_name';
        $from = ' FROM information_schema.columns c';
        if ($definitions) {
            $select .= ', c.is_nullable AS is_nullable';
            if ($driver === 'pgsql') {
                $select .= ', pg_catalog.format_type(a.atttypid, a.atttypmod) AS column_type, c.column_default AS column_default';
                $from .= ' JOIN pg_catalog.pg_namespace n ON n.nspname = c.table_schema'
                    . ' JOIN pg_catalog.pg_class t ON t.relnamespace = n.oid AND t.relname = c.table_name'
                    . ' JOIN pg_catalog.pg_attribute a ON a.attrelid = t.oid AND a.attnum = c.ordinal_position';
            } else {
                $select .= ', c.column_type AS column_type, c.column_default AS column_default, c.extra AS extra';
            }
        }

        $rows = $client->select(
            $select . $from . " WHERE c.table_schema = COALESCE(:schema_name, {$default}) AND c.table_name = :table_name"
                . ($definitions ? ' ORDER BY c.ordinal_position' : ''),
            ['schema_name' => $driver === 'mysql' && $schema === '' ? null : $schema, 'table_name' => $table],
        );
        foreach ($rows as $row) {
            if (!isset($row['table_schema'], $row['column_name'])) {
                throw new \RuntimeException('Invalid column metadata. Expected table_schema and column_name.');
            }
        }
        return $rows;
    }
}
