<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * Physical keys changed between two table definitions, in name order.
 *
 * @internal
 * @phpstan-import-type TableDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 */
final readonly class TableKeyChanges
{
    /** @var array<string, array{?IndexDefinition, ?IndexDefinition}> */
    public array $indexes;

    /** @var array<string, array{?ForeignKeyDefinition, ?ForeignKeyDefinition}> */
    public array $foreignKeys;

    /**
     * @param TableDefinition|null $from
     * @param TableDefinition|null $to
     */
    private function __construct(
        private ?string $driver,
        private ?array $from,
        private ?array $to,
    ) {
        $before = $this->indexes($from);
        $after = $this->indexes($to);
        $indexes = [];
        foreach (self::names($before, $after) as $name) {
            $a = $before[$name] ?? null;
            $b = $after[$name] ?? null;
            if ($a === null || $b === null || $a['columns'] !== $b['columns']
                || ($a['unique'] ?? false) !== ($b['unique'] ?? false)) {
                $indexes[$name] = [$a, $b];
            }
        }
        $this->indexes = $indexes;

        $foreignKeys = [];
        foreach (self::names($from['foreignKeys'] ?? [], $to['foreignKeys'] ?? []) as $name) {
            $a = $from['foreignKeys'][$name] ?? null;
            $b = $to['foreignKeys'][$name] ?? null;
            if ($a === null || $b === null || $a['columns'] !== $b['columns']
                || $a['refTable'] !== $b['refTable'] || $a['refColumns'] !== $b['refColumns']
                || self::action($driver, $a['onUpdate'] ?? null) !== self::action($driver, $b['onUpdate'] ?? null)
                || self::action($driver, $a['onDelete'] ?? null) !== self::action($driver, $b['onDelete'] ?? null)) {
                $foreignKeys[$name] = [$a, $b];
            }
        }
        $this->foreignKeys = $foreignKeys;
    }

    /**
     * @param array<string, TableDefinition> $from
     * @param array<string, TableDefinition> $to
     * @return array<string, self>
     */
    public static function between(?string $driver, array $from, array $to): array
    {
        $from = SchemaSnapshot::resolveKeys($from);
        $to = SchemaSnapshot::resolveKeys($to);
        $changes = [];
        foreach (self::names($from, $to) as $table) {
            $changes[$table] = new self($driver, $from[$table] ?? null, $to[$table] ?? null);
        }
        return $changes;
    }

    /**
     * @param array<string,mixed> $from
     * @param array<string,mixed> $to
     * @return list<string>
     */
    private static function names(array $from, array $to): array
    {
        $names = array_keys($from + $to);
        sort($names, SORT_STRING);
        return $names;
    }

    private static function action(?string $driver, ?string $value): string
    {
        $action = $value ?? 'NO ACTION';
        return $driver === 'mysql' && $action === 'RESTRICT' ? 'NO ACTION' : $action;
    }

    /**
     * Keep temporary drops out of the structural diff. A retained constraint
     * can still block a change to an index or column on either side.
     *
     * @param array<string, self> $tables
     * @return array<string, array{?ForeignKeyDefinition, ?ForeignKeyDefinition}>
     */
    public function foreignKeyOperations(array $tables): array
    {
        $operations = $this->foreignKeys;
        foreach ($this->from['foreignKeys'] ?? [] as $name => $fk) {
            $parent = $tables[$fk['refTable']];
            if ($this->to === null) {
                // A drop removes outbound links. Only links between distinct
                // tables being dropped can block each other, including cycles.
                if ($parent === $this || $parent->to !== null) {
                    unset($operations[$name]);
                }
                continue;
            }
            if (isset($operations[$name])) {
                continue;
            }
            if ($this->disruptsKey($fk['columns'], false) || $parent->disruptsKey($fk['refColumns'], true)) {
                $operations[$name] = [$fk, $this->to['foreignKeys'][$name]];
            }
        }
        ksort($operations, SORT_STRING);
        return $operations;
    }

    /** @param string[] $columns */
    private function disruptsKey(array $columns, bool $referenced): bool
    {
        foreach ($columns as $column) {
            $before = $this->from['columns'][$column];
            $after = $this->to['columns'][$column];
            if (isset(SchemaDiffer::changedColumnFields($this->driver, $before, $after)['type'])) {
                return true;
            }
        }

        if (!$referenced && $this->driver === 'pgsql') {
            return false;
        }
        $primary = $this->from['primaryKey'] ?? [];
        if ($primary !== ($this->to['primaryKey'] ?? []) && $this->supports($primary, $columns)) {
            return true;
        }
        foreach ($this->indexes as [$old]) {
            if ($old !== null && ($this->driver === 'mysql' || ($old['unique'] ?? false))
                && $this->supports($old['columns'], $columns)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $key
     * @param string[] $columns
     */
    private function supports(array $key, array $columns): bool
    {
        if ($this->driver === 'mysql') {
            return array_slice($key, 0, count($columns)) === $columns;
        }
        return count($key) === count($columns) && array_diff($key, $columns) === [];
    }

    /**
     * InnoDB creates a supporting index when no existing key starts with the
     * child columns. Plan it explicitly so a later export and rollback agree.
     *
     * @param TableDefinition|null $table
     * @return array<string, IndexDefinition>
     */
    private function indexes(?array $table): array
    {
        $indexes = $table['indexes'] ?? [];
        if ($this->driver !== 'mysql' || empty($table['foreignKeys'])) {
            return $indexes;
        }

        $foreignKeys = $table['foreignKeys'];
        ksort($foreignKeys, SORT_STRING);
        // A longer key can cover a shorter prefix. Break ties by constraint name.
        uasort($foreignKeys, static fn(array $a, array $b): int => count($b['columns']) <=> count($a['columns']));
        $keys = [$table['primaryKey'] ?? [], ...array_column($indexes, 'columns')];
        foreach ($foreignKeys as $name => $fk) {
            $columns = $fk['columns'];
            foreach ($keys as $key) {
                if ($this->supports($key, $columns)) {
                    continue 2;
                }
            }
            if (isset($indexes[$name])) {
                throw new \InvalidArgumentException("Index '{$name}' does not cover the columns of the foreign key with the same name.");
            }
            $indexes[$name] = ['columns' => $columns, 'unique' => false];
            $keys[] = $columns;
        }
        return $indexes;
    }
}
