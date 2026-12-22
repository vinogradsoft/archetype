<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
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
        return $this->describe(TableChanges::between($driver, $from['tables'], $to['tables']));
    }

    /**
     * @internal
     * @param array<string, TableChanges> $tables
     * @return array{changes:string[],details:array<int,array<string,mixed>>}
     */
    public function describe(array $tables): array
    {
        $changes = [];
        $details = [];

        foreach ($tables as $table => $change) {
            if ($change->from === null) {
                $changes[] = "+ table {$table}";
                $details[] = ['op' => 'add_table', 'table' => $table];
            }
        }
        foreach ($tables as $table => $change) {
            if ($change->to === null) {
                $changes[] = "- table {$table}";
                $details[] = ['op' => 'drop_table', 'table' => $table];
            }
        }
        foreach ($tables as $table => $change) {
            if ($change->from === null || $change->to === null) {
                continue;
            }
            $this->diffColumns($table, $change, $changes, $details);
            $this->diffPrimaryKey($table, $change->from['primaryKey'] ?? [], $change->to['primaryKey'] ?? [], $changes, $details);
            foreach ($change->foreignKeys as $name => [$before, $after]) {
                if ($before !== null) {
                    $this->describeForeignKey($table, $name, $before, false, $changes, $details);
                }
                if ($after !== null) {
                    $this->describeForeignKey($table, $name, $after, true, $changes, $details);
                }
            }
            foreach ($change->indexes as $name => [$before, $after]) {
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
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function diffColumns(string $table, TableChanges $change, array &$changes, array &$details): void
    {
        foreach ($change->addedColumns as $col) {
            $changes[] = "+ column {$table}.{$col}";
            $details[] = ['op' => 'add_column', 'table' => $table, 'column' => $col];
        }
        foreach ($change->droppedColumns as $col) {
            $changes[] = "- column {$table}.{$col}";
            $details[] = ['op' => 'drop_column', 'table' => $table, 'column' => $col];
        }
        foreach ($change->alteredColumns as $col => $fields) {
            $a = $change->from['columns'][$col];
            $b = $change->to['columns'][$col];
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
