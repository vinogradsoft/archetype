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
     * @return array{changes:list<string>,details:list<array<string,mixed>>}
     */
    public function diff(array $from, array $to, ?string $driver = null): array
    {
        $drivers = SchemaSnapshot::declaredDrivers($from, $to, $driver);
        $driver = count($drivers) === 1 ? $drivers[0] : null;
        $details = $this->details(TableChanges::between($driver, $from['tables'], $to['tables']));
        return ['changes' => array_map(self::label(...), $details), 'details' => $details];
    }

    /**
     * @internal Both structural and SQL diffs use these facts. Only a structural diff needs labels.
     * @param array<string, TableChanges> $tables
     * @return list<array<string,mixed>>
     */
    public function details(array $tables): array
    {
        $details = [];
        foreach ($tables as $table => $change) {
            if ($change->from === null) {
                $details[] = ['op' => 'add_table', 'table' => $table];
            }
        }
        foreach ($tables as $table => $change) {
            if ($change->to === null) {
                $details[] = ['op' => 'drop_table', 'table' => $table];
            }
        }
        foreach ($tables as $table => $change) {
            if ($change->from === null || $change->to === null) {
                continue;
            }
            foreach ($change->addedColumns as $column) {
                $details[] = ['op' => 'add_column', 'table' => $table, 'column' => $column];
            }
            foreach ($change->droppedColumns as $column) {
                $details[] = ['op' => 'drop_column', 'table' => $table, 'column' => $column];
            }
            foreach ($change->alteredColumns as $column => $fields) {
                foreach ($fields as $field => $_) {
                    $details[] = [
                        'op' => 'alter_column', 'table' => $table, 'column' => $column, 'field' => $field,
                        'from' => $change->from['columns'][$column][$field] ?? null,
                        'to' => $change->to['columns'][$column][$field] ?? null,
                    ];
                }
            }
            $fromKey = $change->from['primaryKey'] ?? [];
            $toKey = $change->to['primaryKey'] ?? [];
            if ($fromKey !== $toKey) {
                $details[] = ['op' => 'alter_primary_key', 'table' => $table, 'from' => $fromKey, 'to' => $toKey];
            }
            foreach ($change->foreignKeys as $name => [$before, $after]) {
                if ($before !== null) {
                    $details[] = self::foreignKey('drop_fk', $table, $name, $before);
                }
                if ($after !== null) {
                    $details[] = self::foreignKey('add_fk', $table, $name, $after);
                }
            }
            foreach ($change->indexes as $name => [$before, $after]) {
                if ($before === null) {
                    $details[] = ['op' => 'add_index', 'table' => $table, 'index' => $name, 'def' => $after];
                } elseif ($after === null) {
                    $details[] = ['op' => 'drop_index', 'table' => $table, 'index' => $name, 'def' => $before];
                } else {
                    $details[] = [
                        'op' => 'alter_index', 'table' => $table, 'index' => $name,
                        'from' => $before, 'to' => $after,
                    ];
                }
            }
        }
        return $details;
    }

    /**
     * @param ForeignKeyDefinition $fk
     * @return array<string,mixed>
     */
    private static function foreignKey(string $op, string $table, string $name, array $fk): array
    {
        $label = implode(',', $fk['columns']) . ' -> ' . $fk['refTable'] . '(' . implode(',', $fk['refColumns']) . ')';
        return [
            'op' => $op, 'table' => $table,
            'fk' => ['name' => $name, 'label' => $label] + $fk + ['onUpdate' => null, 'onDelete' => null],
        ];
    }

    /** @param array<string,mixed> $detail */
    private static function label(array $detail): string
    {
        $table = $detail['table'];
        return match ($detail['op']) {
            'add_table' => "+ table {$table}",
            'drop_table' => "- table {$table}",
            'add_column' => "+ column {$table}.{$detail['column']}",
            'drop_column' => "- column {$table}.{$detail['column']}",
            'alter_column' => "~ column {$table}.{$detail['column']} {$detail['field']}: "
                . self::value($detail['from']) . ' -> ' . self::value($detail['to']),
            'alter_primary_key' => "~ primary key {$table}: " . self::value($detail['from']) . ' -> ' . self::value($detail['to']),
            'add_fk', 'drop_fk' => ($detail['op'] === 'add_fk' ? '+' : '-')
                . " foreign key {$table}.{$detail['fk']['name']}: {$detail['fk']['label']}",
            'add_index' => "+ index {$table}.{$detail['index']}",
            'drop_index' => "- index {$table}.{$detail['index']}",
            'alter_index' => "~ index {$table}.{$detail['index']}",
            default => throw new \LogicException('Unknown schema change.'),
        };
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_string($value) => $value,
            default => json_encode($value['literal'] ?? $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        };
    }
}
