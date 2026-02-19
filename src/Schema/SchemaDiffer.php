<?php
declare(strict_types=1);

namespace Archetype\Schema;

final class SchemaDiffer
{
    /**
     * @param array $from
     * @param array $to
     * @return array{changes: string[], details: array<int,array<string,mixed>>}
     */
    public function diff(array $from, array $to): array
    {
        $changes = [];
        $details = [];

        $fromTables = $from['tables'] ?? [];
        $toTables = $to['tables'] ?? [];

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
            $fromTable = $fromTables[$table] ?? [];
            $toTable = $toTables[$table] ?? [];

            $this->diffColumns($table, $fromTable['columns'] ?? [], $toTable['columns'] ?? [], $changes, $details);
            $this->diffPrimaryKey($table, $fromTable['primaryKey'] ?? [], $toTable['primaryKey'] ?? [], $changes, $details);
            $this->diffForeignKeys($table, $fromTable['foreignKeys'] ?? [], $toTable['foreignKeys'] ?? [], $changes, $details);
            $this->diffIndexes($table, $fromTable['indexes'] ?? [], $toTable['indexes'] ?? [], $changes, $details);
        }

        return ['changes' => $changes, 'details' => $details];
    }

    /**
     * @param array<string,array{type:string,nullable:bool,default:mixed}> $from
     * @param array<string,array{type:string,nullable:bool,default:mixed}> $to
     * @param string[] $changes
     * @param array<int,array<string,mixed>> $details
     */
    private function diffColumns(string $table, array $from, array $to, array &$changes, array &$details): void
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
            if (($a['type'] ?? null) !== ($b['type'] ?? null)) {
                $changes[] = "~ column {$table}.{$col} type: {$a['type']} -> {$b['type']}";
                $details[] = ['op' => 'alter_column', 'table' => $table, 'column' => $col, 'field' => 'type', 'from' => $a['type'], 'to' => $b['type']];
            }
            if (($a['nullable'] ?? null) !== ($b['nullable'] ?? null)) {
                $changes[] = "~ column {$table}.{$col} nullable: " . ($a['nullable'] ? 'true' : 'false') . ' -> ' . ($b['nullable'] ? 'true' : 'false');
                $details[] = ['op' => 'alter_column', 'table' => $table, 'column' => $col, 'field' => 'nullable', 'from' => $a['nullable'], 'to' => $b['nullable']];
            }
            if (($a['default'] ?? null) !== ($b['default'] ?? null)) {
                $fromDef = $a['default'] === null ? 'NULL' : (string)$a['default'];
                $toDef = $b['default'] === null ? 'NULL' : (string)$b['default'];
                $changes[] = "~ column {$table}.{$col} default: {$fromDef} -> {$toDef}";
                $details[] = ['op' => 'alter_column', 'table' => $table, 'column' => $col, 'field' => 'default', 'from' => $a['default'], 'to' => $b['default']];
            }
        }
    }

    /**
     * @param string[] $from
     * @param string[] $to
     */
    private function diffPrimaryKey(string $table, array $from, array $to, array &$changes, array &$details): void
    {
        $fromKey = implode(',', $from);
        $toKey = implode(',', $to);
        if ($fromKey !== $toKey) {
            $changes[] = "~ primary key {$table}: [{$fromKey}] -> [{$toKey}]";
            $details[] = ['op' => 'alter_primary_key', 'table' => $table, 'from' => $from, 'to' => $to];
        }
    }

    /**
     * @param array<string,array{columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}> $from
     * @param array<string,array{columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}> $to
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
     * @param array<string,array{columns:string[],unique:bool}> $from
     * @param array<string,array{columns:string[],unique:bool}> $to
     */
    private function diffIndexes(string $table, array $from, array $to, array &$changes, array &$details): void
    {
        $fromNames = array_keys($from);
        $toNames = array_keys($to);
        sort($fromNames);
        sort($toNames);

        foreach (array_diff($toNames, $fromNames) as $name) {
            $changes[] = "+ index {$table}.{$name}";
            $details[] = ['op' => 'add_index', 'table' => $table, 'index' => $name, 'def' => $to[$name] ?? null];
        }
        foreach (array_diff($fromNames, $toNames) as $name) {
            $changes[] = "- index {$table}.{$name}";
            $details[] = ['op' => 'drop_index', 'table' => $table, 'index' => $name, 'def' => $from[$name] ?? null];
        }
        foreach (array_intersect($fromNames, $toNames) as $name) {
            $a = $from[$name] ?? null;
            $b = $to[$name] ?? null;
            if (!is_array($a) || !is_array($b)) {
                continue;
            }
            $aCols = $a['columns'] ?? [];
            $bCols = $b['columns'] ?? [];
            $aUnique = (bool)($a['unique'] ?? false);
            $bUnique = (bool)($b['unique'] ?? false);
            if ($aCols !== $bCols || $aUnique !== $bUnique) {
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
     * @param array<string,array{columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}> $fks
     * @return array<string,array{label:string,columns:string[],refTable:string,refColumns:string[],onUpdate:?string,onDelete:?string}>
     */
    private function fkSignatureMap(array $fks): array
    {
        $out = [];
        foreach ($fks as $name => $fk) {
            $columns = $fk['columns'] ?? [];
            $refColumns = $fk['refColumns'] ?? [];
            $refTable = $fk['refTable'] ?? '';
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
