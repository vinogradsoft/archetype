<?php
declare(strict_types=1);

namespace Archetype\Schema;

use InvalidArgumentException;

/**
 * @internal
 * @phpstan-import-type Literal from MySqlDefault
 * @phpstan-type ColumnDefinition array{type:string, nullable:bool, default?:string|int|float|bool|Literal|null}
 * @phpstan-type IndexDefinition array{columns:string[], unique?:bool}
 * @phpstan-type ForeignKeyDefinition array{
 *     columns:string[], refTable:string, refColumns:string[], onUpdate?:?string, onDelete?:?string
 * }
 * @phpstan-type TableDefinition array{
 *     columns:array<string,ColumnDefinition>,
 *     primaryKey?:string[],
 *     indexes?:array<string,IndexDefinition>,
 *     foreignKeys?:array<string,ForeignKeyDefinition>
 * }
 * @phpstan-type Snapshot array{driver?:string, schema?:string, tables:array<string,TableDefinition>}
 */
final class SchemaSnapshot
{
    /**
     * @param Snapshot $from
     * @param Snapshot $to
     * @return list<string>
     */
    public static function declaredDrivers(array $from, array $to, ?string $explicit): array
    {
        $drivers = [];
        foreach ([$from['driver'] ?? null, $to['driver'] ?? null, $explicit] as $name) {
            if ($name !== null && $name !== '' && !in_array($name, $drivers, true)) {
                $drivers[] = $name;
            }
        }
        return $drivers;
    }

    /**
     * Resolve defaults and key references once the driver and all tables are known.
     *
     * @param array<string,TableDefinition> $tables
     * @return array<string,TableDefinition>
     */
    public static function resolve(?string $driver, array $tables): array
    {
        foreach ($tables as $name => $table) {
            foreach ($table['columns'] as $column => $definition) {
                $default = $definition['default'] ?? null;
                if ($default === null) {
                    continue;
                }
                if ($driver === 'mysql') {
                    $value = MySqlDefault::fromSnapshot(
                        $default, $definition['type'], $definition['nullable'], "tables.{$name}.columns.{$column}.default"
                    );
                    if ($value !== $default) {
                        $tables[$name]['columns'][$column] = ['default' => $value] + $definition;
                    }
                } elseif (is_array($default)) {
                    throw new InvalidArgumentException("Literal defaults require MySQL at tables.{$name}.columns.{$column}.default.");
                }
            }
            $primaryKey = $table['primaryKey'] ?? [];
            if ($primaryKey !== []) {
                self::requireColumns($table, $primaryKey, "tables.{$name}.primaryKey");
            }
            foreach ($table['indexes'] ?? [] as $id => $index) {
                self::requireColumns($table, $index['columns'], "tables.{$name}.indexes.{$id}.columns");
            }
            foreach ($table['foreignKeys'] ?? [] as $id => $key) {
                $path = "tables.{$name}.foreignKeys.{$id}";
                self::requireColumns($table, $key['columns'], $path . '.columns');
                $parent = $key['refTable'];
                if (!isset($tables[$parent])) {
                    throw new InvalidArgumentException("Unknown table '{$parent}' at {$path}.refTable.");
                }
                if (count($key['columns']) !== count($key['refColumns'])) {
                    throw new InvalidArgumentException("Expected the same number of columns and refColumns at {$path}.");
                }
                self::requireColumns($tables[$parent], $key['refColumns'], $path . '.refColumns');
                $normalized = $key;
                foreach (['onUpdate' => 'ON UPDATE', 'onDelete' => 'ON DELETE'] as $field => $context) {
                    if (isset($key[$field])) {
                        $normalized[$field] = self::foreignKeyAction($key[$field], $context, $path);
                    }
                }
                if ($normalized !== $key) {
                    $tables[$name]['foreignKeys'][$id] = $normalized;
                }
            }
        }
        return $tables;
    }

    /**
     * @param TableDefinition $table
     * @param string[] $columns
     */
    private static function requireColumns(array $table, array $columns, string $path): void
    {
        if ($columns === []) {
            throw new InvalidArgumentException("Expected at least one column at {$path}.");
        }
        $seen = [];
        foreach ($columns as $column) {
            if (!isset($table['columns'][$column])) {
                throw new InvalidArgumentException("Unknown column '{$column}' at {$path}.");
            }
            if (isset($seen[$column])) {
                throw new InvalidArgumentException("Duplicate column '{$column}' at {$path}.");
            }
            $seen[$column] = true;
        }
    }

    private static function foreignKeyAction(string $value, string $context, string $path): ?string
    {
        $action = strtoupper((string)preg_replace('/ +/', ' ', trim($value, ' ')));
        if ($action === '') {
            return null;
        }
        if (!in_array($action, ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'], true)) {
            throw new \RuntimeException("Unsafe foreign key {$context} action at {$path}.");
        }
        return $action;
    }

    /** @return Snapshot */
    public static function fromJson(string $json): array
    {
        $data = json_decode($json, true, flags: JSON_BIGINT_AS_STRING);
        if (!is_array($data) || !is_array($data['tables'] ?? null)) {
            throw new InvalidArgumentException('Expected a tables object. Use an empty object for an empty schema.');
        }
        foreach (['driver', 'schema'] as $key) {
            if (array_key_exists($key, $data) && !is_string($data[$key])) {
                throw new InvalidArgumentException("Expected a string at {$key}.");
            }
        }
        foreach ($data['tables'] as $name => $table) {
            if (!is_string($name) || $name === '' || !is_array($table) || !is_array($table['columns'] ?? null)) {
                throw new InvalidArgumentException("Expected a named table with columns at tables.{$name}.");
            }
            foreach ($table['columns'] as $column => $def) {
                if (!is_string($column) || $column === '' || !is_array($def)
                    || !is_string($def['type'] ?? null) || trim($def['type']) === ''
                    || !is_bool($def['nullable'] ?? null)
                    || (isset($def['default']) && !is_scalar($def['default']) && !MySqlDefault::isLiteral($def['default']))) {
                    throw new InvalidArgumentException("Invalid column at tables.{$name}.columns.{$column}.");
                }
            }
            if (array_key_exists('primaryKey', $table)) {
                self::checkColumns($table['primaryKey'], "tables.{$name}.primaryKey");
            }
            foreach (['indexes', 'foreignKeys'] as $key) {
                if (array_key_exists($key, $table) && !is_array($table[$key])) {
                    throw new InvalidArgumentException("Expected an object at tables.{$name}.{$key}.");
                }
                foreach ($table[$key] ?? [] as $id => $def) {
                    $path = "tables.{$name}.{$key}.{$id}";
                    if (!is_string($id) || $id === '' || !is_array($def)) {
                        throw new InvalidArgumentException("Invalid definition at {$path}.");
                    }
                    self::checkColumns($def['columns'] ?? null, $path . '.columns');
                    if ($key === 'indexes') {
                        if (array_key_exists('unique', $def) && !is_bool($def['unique'])) {
                            throw new InvalidArgumentException("Expected a boolean at {$path}.unique.");
                        }
                        continue;
                    }

                    if (!is_string($def['refTable'] ?? null) || $def['refTable'] === '') {
                        throw new InvalidArgumentException("Expected a table name at {$path}.refTable.");
                    }
                    self::checkColumns($def['refColumns'] ?? null, $path . '.refColumns');
                    foreach (['onDelete', 'onUpdate'] as $action) {
                        if (isset($def[$action]) && !is_string($def[$action])) {
                            throw new InvalidArgumentException("Expected an action at {$path}.{$action}.");
                        }
                    }
                }
            }
        }
        return $data;
    }

    private static function checkColumns(mixed $columns, string $path): void
    {
        if (!is_array($columns) || !array_is_list($columns)) {
            throw new InvalidArgumentException("Expected a list of column names at {$path}.");
        }
        foreach ($columns as $column) {
            if (!is_string($column) || $column === '') {
                throw new InvalidArgumentException("Expected a non-empty column name at {$path}.");
            }
        }
    }
}
