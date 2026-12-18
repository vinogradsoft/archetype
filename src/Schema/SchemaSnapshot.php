<?php
declare(strict_types=1);

namespace Archetype\Schema;

use InvalidArgumentException;

/**
 * @internal
 * @phpstan-type ColumnDefinition array{type:string, nullable:bool, default?:mixed}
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

    /** @return Snapshot */
    public static function fromJson(string $json): array
    {
        $data = json_decode($json, true);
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
                    || (isset($def['default']) && !is_scalar($def['default']))) {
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
