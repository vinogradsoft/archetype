<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * One comparison per table, shared by the structural report and both SQL directions.
 *
 * @internal
 * @phpstan-import-type TableDefinition from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 */
final readonly class TableChanges
{
    /**
     * @param TableDefinition|null $from
     * @param TableDefinition|null $to
     * @param list<string> $addedColumns
     * @param list<string> $droppedColumns
     * @param array<string, array{type?:true,nullable?:true,default?:true}> $alteredColumns
     * @param array<string, array{?IndexDefinition, ?IndexDefinition}> $indexes
     * @param array<string, array{?ForeignKeyDefinition, ?ForeignKeyDefinition}> $foreignKeys
     */
    private function __construct(
        private ?string $driver,
        public ?array $from,
        public ?array $to,
        public array $addedColumns = [],
        public array $droppedColumns = [],
        public array $alteredColumns = [],
        public array $indexes = [],
        public array $foreignKeys = [],
    ) {
    }

    /**
     * @param array<string, TableDefinition> $from
     * @param array<string, TableDefinition> $to
     * @return array<string, self>
     */
    public static function between(?string $driver, array $from, array $to): array
    {
        $same = $from === $to;
        $from = SchemaSnapshot::resolve($driver, $from);
        // Equal inputs need validation once, but no per-table operations in either direction.
        if ($same) {
            return [];
        }
        $to = SchemaSnapshot::resolve($driver, $to);
        $changes = [];
        foreach (self::names($from, $to) as $table) {
            $changes[$table] = self::compare($driver, $from[$table] ?? null, $to[$table] ?? null);
        }
        return $changes;
    }

    /**
     * @param TableDefinition|null $from
     * @param TableDefinition|null $to
     */
    private static function compare(?string $driver, ?array $from, ?array $to): self
    {
        if ($from === $to) {
            return new self($driver, $from, $to);
        }

        $added = $dropped = $altered = [];
        if ($from !== null && $to !== null && $from['columns'] !== $to['columns']) {
            foreach (self::names($from['columns'], $to['columns']) as $column) {
                $old = $from['columns'][$column] ?? null;
                $new = $to['columns'][$column] ?? null;
                if ($old === null) {
                    $added[] = $column;
                } elseif ($new === null) {
                    $dropped[] = $column;
                } else {
                    $fields = self::changedColumnFields($driver, $old, $new);
                    if ($fields !== []) {
                        $altered[$column] = $fields;
                    }
                }
            }
        }

        $before = self::indexes($driver, $from);
        $after = self::indexes($driver, $to);
        $indexes = [];
        foreach (self::names($before, $after) as $name) {
            $a = $before[$name] ?? null;
            $b = $after[$name] ?? null;
            if ($a === null || $b === null || $a['columns'] !== $b['columns']
                || ($a['unique'] ?? false) !== ($b['unique'] ?? false)) {
                $indexes[$name] = [$a, $b];
            }
        }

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
        return new self($driver, $from, $to, $added, $dropped, $altered, $indexes, $foreignKeys);
    }

    public function reversed(): self
    {
        if ($this->from === $this->to) {
            return $this;
        }
        return new self(
            $this->driver,
            $this->to,
            $this->from,
            $this->droppedColumns,
            $this->addedColumns,
            $this->alteredColumns,
            array_map(static fn(array $pair): array => [$pair[1], $pair[0]], $this->indexes),
            array_map(static fn(array $pair): array => [$pair[1], $pair[0]], $this->foreignKeys),
        );
    }

    /**
     * @param ColumnDefinition $from
     * @param ColumnDefinition $to
     * @return array{type?:true,nullable?:true,default?:true}
     */
    private static function changedColumnFields(?string $driver, array $from, array $to): array
    {
        $fields = [];
        if ($from['type'] !== $to['type'] && self::typeKey($driver, $from['type']) !== self::typeKey($driver, $to['type'])) {
            $fields['type'] = true;
        }
        if ($from['nullable'] !== $to['nullable']) {
            $fields['nullable'] = true;
        }
        // The MySQL catalogs cannot distinguish DEFAULT NULL on a nullable column from no clause.
        $implicit = $driver === 'mysql' ? 'NULL' : null;
        if (($from['default'] ?? $implicit) !== ($to['default'] ?? $implicit)) {
            $fields['default'] = true;
        }
        return $fields;
    }

    private static function typeKey(?string $driver, string $type): string
    {
        if ($driver !== 'pgsql' && $driver !== 'mysql') {
            return $type;
        }

        return match (strtolower(trim($type))) {
            'integer', 'int' => 'integer',
            'int(11)', 'integer(11)' => $driver === 'mysql' ? 'integer' : $type,
            default => $type,
        };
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
        $targetKeys = $this->to['foreignKeys'] ?? [];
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
                $operations[$name] = [$fk, $targetKeys[$name]];
            }
        }
        ksort($operations, SORT_STRING);
        return $operations;
    }

    /** @param string[] $columns */
    private function disruptsKey(array $columns, bool $referenced): bool
    {
        foreach ($columns as $column) {
            if (isset($this->alteredColumns[$column]['type'])) {
                return true;
            }
        }

        if (!$referenced && $this->driver === 'pgsql') {
            return false;
        }
        $primary = $this->from['primaryKey'] ?? [];
        if ($primary !== ($this->to['primaryKey'] ?? []) && self::supports($this->driver, $primary, $columns)) {
            return true;
        }
        foreach ($this->indexes as [$old]) {
            if ($old !== null && ($this->driver === 'mysql' || ($old['unique'] ?? false))
                && self::supports($this->driver, $old['columns'], $columns)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $key
     * @param string[] $columns
     */
    private static function supports(?string $driver, array $key, array $columns): bool
    {
        if ($driver === 'mysql') {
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
    private static function indexes(?string $driver, ?array $table): array
    {
        $indexes = $table['indexes'] ?? [];
        $foreignKeys = $table['foreignKeys'] ?? [];
        if ($driver !== 'mysql' || $foreignKeys === []) {
            return $indexes;
        }

        ksort($foreignKeys, SORT_STRING);
        // A longer key can cover a shorter prefix. Break ties by constraint name.
        uasort($foreignKeys, static fn(array $a, array $b): int => count($b['columns']) <=> count($a['columns']));
        $keys = [$table['primaryKey'] ?? [], ...array_column($indexes, 'columns')];
        foreach ($foreignKeys as $name => $fk) {
            $columns = $fk['columns'];
            foreach ($keys as $key) {
                if (self::supports($driver, $key, $columns)) {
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
