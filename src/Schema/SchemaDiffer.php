<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 */
final class SchemaDiffer
{
    /**
     * @param Snapshot $from
     * @param Snapshot $to
     * @return array{changes: string[], details: array<int,array<string,mixed>>}
     */
    public function diff(array $from, array $to, ?string $driver = null): array
    {
        $drivers = SchemaSnapshot::declaredDrivers($from, $to, $driver);
        $driver = count($drivers) === 1 ? $drivers[0] : null;
        $changes = [];
        $details = [];

        $fromTables = $from['tables'];
        $toTables = $to['tables'];

        $keyChanges = TableKeyChanges::between($driver, $fromTables, $toTables);
        $fromTableNames = array_keys($fromTables);
        $toTableNames = array_keys($toTables);
        sort($fromTableNames);
        sort($toTableNames);

        foreach (array_diff($toTableNames, $fromTableNames) as $table) {
            $changes[] = "+ table {$table}";
            $details[] = ['op' => 'add_table', 'table' => $table];
        }
        foreach (array_diff($fromTableNames, $toTableNames) as $table) {
            $changes[] = "- table {$table}";
            $details[] = ['op' => 'drop_table', 'table' => $table];
        }

        $common = array_intersect($fromTableNames, $toTableNames);
        foreach ($common as $table) {
            $fromTable = $fromTables[$table];
            $toTable = $toTables[$table];

            $this->diffColumns($driver, $table, $fromTable['columns'], $toTable['columns'], $changes, $details);
            $this->diffPrimaryKey($table, $fromTable['primaryKey'] ?? [], $toTable['primaryKey'] ?? [], $changes, $details);
            $keys = $keyChanges[$table];
            foreach ($keys->foreignKeys as $name => [$before, $after]) {
                if ($before !== null) {
                    $this->describeForeignKey($table, $name, $before, false, $changes, $details);
                }
                if ($after !== null) {
                    $this->describeForeignKey($table, $name, $after, true, $changes, $details);
                }
            }
            foreach ($keys->indexes as $name => [$before, $after]) {
                if ($before === null) {
                    $changes[] = "+ index {$table}.{$name}";
                    $details[] = ['op' => 'add_index', 'table' => $table, 'index' => $name, 'def' => $after];
                } elseif ($after === null) {
                    $changes[] = "- index {$table}.{$name}";
                    $details[] = ['op' => 'drop_index', 'table' => $table, 'index' => $name, 'def' => $before];
                } else {
                    $changes[] = "~ index {$table}.{$name}";
                    $details[] = [
                        'op' => 'alter_index',
                        'table' => $table,
                        'index' => $name,
                        'from' => $before,
                        'to' => $after,
                    ];
                }
            }
        }

        return ['changes' => $changes, 'details' => $details];
    }

    /**
     * @internal
     * @param ColumnDefinition $from
     * @param ColumnDefinition $to
     * @return array{type?:true,nullable?:true,default?:true}
     */
    public static function changedColumnFields(?string $driver, array $from, array $to): array
    {
        $fields = [];
        if ($from['type'] !== $to['type'] && self::typeKey($driver, $from['type']) !== self::typeKey($driver, $to['type'])) {
            $fields['type'] = true;
        }
        if ($from['nullable'] !== $to['nullable']) {
            $fields['nullable'] = true;
        }
        if (($from['default'] ?? null) !== ($to['default'] ?? null)) {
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
     * @param array<string,ColumnDefinition> $from
     * @param array<string,ColumnDefinition> $to
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function diffColumns(?string $driver, string $table, array $from, array $to, array &$changes, array &$details): void
    {
        $fromCols = array_keys($from);
        $toCols = array_keys($to);
        sort($fromCols);
        sort($toCols);

        foreach (array_diff($toCols, $fromCols) as $col) {
            $changes[] = "+ column {$table}.{$col}";
            $details[] = ['op' => 'add_column', 'table' => $table, 'column' => $col];
        }
        foreach (array_diff($fromCols, $toCols) as $col) {
            $changes[] = "- column {$table}.{$col}";
            $details[] = ['op' => 'drop_column', 'table' => $table, 'column' => $col];
        }
        foreach (array_intersect($fromCols, $toCols) as $col) {
            $a = $from[$col];
            $b = $to[$col];
            $fields = self::changedColumnFields($driver, $a, $b);
            if (isset($fields['type'])) {
                $changes[] = "~ column {$table}.{$col} type: {$a['type']} -> {$b['type']}";
                $details[] = ['op' => 'alter_column', 'table' => $table, 'column' => $col, 'field' => 'type', 'from' => $a['type'], 'to' => $b['type']];
            }
            if (isset($fields['nullable'])) {
                $changes[] = "~ column {$table}.{$col} nullable: " . ($a['nullable'] ? 'true' : 'false') . ' -> ' . ($b['nullable'] ? 'true' : 'false');
                $details[] = ['op' => 'alter_column', 'table' => $table, 'column' => $col, 'field' => 'nullable', 'from' => $a['nullable'], 'to' => $b['nullable']];
            }
            if (isset($fields['default'])) {
                $oldDefault = $a['default'] ?? null;
                $newDefault = $b['default'] ?? null;
                $fromDef = $oldDefault === null ? 'NULL' : (string)$oldDefault;
                $toDef = $newDefault === null ? 'NULL' : (string)$newDefault;
                $changes[] = "~ column {$table}.{$col} default: {$fromDef} -> {$toDef}";
                $details[] = ['op' => 'alter_column', 'table' => $table, 'column' => $col, 'field' => 'default', 'from' => $oldDefault, 'to' => $newDefault];
            }
        }
    }

    /**
     * @param string[] $from
     * @param string[] $to
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function diffPrimaryKey(string $table, array $from, array $to, array &$changes, array &$details): void
    {
        if ($from !== $to) {
            $fromKey = json_encode($from, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $toKey = json_encode($to, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $changes[] = "~ primary key {$table}: {$fromKey} -> {$toKey}";
            $details[] = ['op' => 'alter_primary_key', 'table' => $table, 'from' => $from, 'to' => $to];
        }
    }

    /**
     * @param ForeignKeyDefinition $fk
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function describeForeignKey(
        string $table,
        string $name,
        array $fk,
        bool $added,
        array &$changes,
        array &$details,
    ): void {
        $label = implode(',', $fk['columns']) . ' -> ' . $fk['refTable'] . '(' . implode(',', $fk['refColumns']) . ')';
        $changes[] = ($added ? '+' : '-') . " foreign key {$table}.{$name}: {$label}";
        $details[] = [
            'op' => $added ? 'add_fk' : 'drop_fk',
            'table' => $table,
            'fk' => ['name' => $name, 'label' => $label] + $fk + ['onUpdate' => null, 'onDelete' => null],
        ];
    }
}
