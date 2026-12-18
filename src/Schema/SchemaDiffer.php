<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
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
            $this->diffForeignKeys($table, $fromTable['foreignKeys'] ?? [], $toTable['foreignKeys'] ?? [], $changes, $details);
            $this->diffIndexes($table, $fromTable['indexes'] ?? [], $toTable['indexes'] ?? [], $changes, $details);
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
     * @param array<string,ForeignKeyDefinition> $from
     * @param array<string,ForeignKeyDefinition> $to
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function diffForeignKeys(string $table, array $from, array $to, array &$changes, array &$details): void
    {
        $fromSig = $this->fkSignatureMap($from);
        $toSig = $this->fkSignatureMap($to);

        foreach (array_diff_key($toSig, $fromSig) as $sig => $info) {
            $changes[] = "+ foreign key {$table}: {$info['label']}";
            $details[] = ['op' => 'add_fk', 'table' => $table, 'fk' => $info];
        }
        foreach (array_diff_key($fromSig, $toSig) as $sig => $info) {
            $changes[] = "- foreign key {$table}: {$info['label']}";
            $details[] = ['op' => 'drop_fk', 'table' => $table, 'fk' => $info];
        }
    }

    /**
     * @param array<string,IndexDefinition> $from
     * @param array<string,IndexDefinition> $to
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function diffIndexes(string $table, array $from, array $to, array &$changes, array &$details): void
    {
        $fromNames = array_keys($from);
        $toNames = array_keys($to);
        sort($fromNames);
        sort($toNames);

        foreach (array_diff($toNames, $fromNames) as $name) {
            $changes[] = "+ index {$table}.{$name}";
            $details[] = ['op' => 'add_index', 'table' => $table, 'index' => $name, 'def' => $to[$name]];
        }
        foreach (array_diff($fromNames, $toNames) as $name) {
            $changes[] = "- index {$table}.{$name}";
            $details[] = ['op' => 'drop_index', 'table' => $table, 'index' => $name, 'def' => $from[$name]];
        }
        foreach (array_intersect($fromNames, $toNames) as $name) {
            $a = $from[$name];
            $b = $to[$name];
            if ($a['columns'] !== $b['columns'] || ($a['unique'] ?? false) !== ($b['unique'] ?? false)) {
                $changes[] = "~ index {$table}.{$name}";
                $details[] = [
                    'op' => 'alter_index',
                    'table' => $table,
                    'index' => $name,
                    'from' => $a,
                    'to' => $b,
                ];
            }
        }
    }

    /**
     * @param array<string,ForeignKeyDefinition> $fks
     * @return array<string,array{label:string,columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}>
     */
    private function fkSignatureMap(array $fks): array
    {
        $out = [];
        foreach ($fks as $name => $fk) {
            $columns = $fk['columns'];
            $refColumns = $fk['refColumns'];
            $refTable = $fk['refTable'];
            $onUpdate = $fk['onUpdate'] ?? null;
            $onDelete = $fk['onDelete'] ?? null;
            $sig = implode(',', $columns) . '->' . $refTable . '(' . implode(',', $refColumns) . ')';
            $sig .= '|U:' . ($onUpdate ?? '') . '|D:' . ($onDelete ?? '');
            $label = implode(',', $columns) . ' -> ' . $refTable . '(' . implode(',', $refColumns) . ')';
            $out[$sig] = [
                'label' => $label,
                'columns' => $columns,
                'refTable' => $refTable,
                'refColumns' => $refColumns,
                'onUpdate' => $onUpdate,
                'onDelete' => $onDelete,
            ];
        }
        return $out;
    }
}
