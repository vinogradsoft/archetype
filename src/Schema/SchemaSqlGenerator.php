<?php
declare(strict_types=1);

namespace Archetype\Schema;

use Archetype\Sql\SqlIdentifiers;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlScan;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 * @phpstan-import-type TableDefinition from SchemaSnapshot
 * @phpstan-import-type Compatibility from SchemaCompatibilityChecker
 * @phpstan-import-type Statement from SchemaOperation
 * @phpstan-import-type DirectionRisk from SchemaOperation
 * @phpstan-type Direction array{
 *   statements:list<string>,
 *   affectedTables:list<string>,
 *   compatibility:Compatibility,
 *   manual:list<array<string,mixed>>,
 *   risk:DirectionRisk,
 *   idempotent:bool,
 *   idempotencyWarnings:list<string>
 * }
 * @phpstan-type RollbackPolicy array{mode:'auto'|'manual-only',reasons:list<string>}
 * @phpstan-type SqlDiff array{
 *   driver:'pgsql'|'mysql',schema:string,up:Direction,down:Direction,rollbackPolicy:RollbackPolicy
 * }
 */
final class SchemaSqlGenerator
{
    /**
     * @param Snapshot $from
     * @param Snapshot $to
     * @return SqlDiff
     */
    public function generate(
        array $from,
        array $to,
        ?string $driver = null,
        ?string $schema = null,
    ): array {
        $driver = $this->resolveDriver(SchemaSnapshot::declaredDrivers($from, $to, $driver));
        if ($schema === null || $schema === '') {
            $schema = ($to['schema'] ?? '') !== '' ? $to['schema'] : ($from['schema'] ?? '');
        }
        $changes = TableChanges::between($driver, $from['tables'], $to['tables']);
        $up = $this->direction($driver, $changes);
        $down = $this->direction($driver, array_map(static fn(TableChanges $table) => $table->reversed(), $changes));
        return [
            'driver' => $driver,
            'schema' => $schema,
            'up' => $up,
            'down' => $down,
            'rollbackPolicy' => self::rollbackPolicy($up, $down),
        ];
    }

    /**
     * @param list<string> $drivers
     * @return 'pgsql'|'mysql'
     */
    private function resolveDriver(array $drivers): string
    {
        $resolved = null;
        foreach ($drivers as $driver) {
            if ($driver !== 'pgsql' && $driver !== 'mysql') {
                throw new \InvalidArgumentException("Unsupported schema SQL driver '{$driver}'.");
            }
            if ($resolved !== null) {
                throw new \InvalidArgumentException("Conflicting schema SQL drivers '{$resolved}' and '{$driver}'.");
            }
            $resolved = $driver;
        }
        return $resolved ?? throw new \InvalidArgumentException('A database driver is required to generate schema SQL. Specify --db pg|mysql.');
    }

    /**
     * @param array<string, TableChanges> $changes
     * @return Direction
     */
    private function direction(string $driver, array $changes): array
    {
        $details = (new SchemaDiffer())->details($changes);
        $affected = array_fill_keys(array_column($details, 'table'), true);
        $dropForeignKeys = $dropTables = $dropIndexes = [];
        $createTables = $alterTables = $createIndexes = $addForeignKeys = [];

        foreach ($changes as $table => $change) {
            if ($change->to === null) {
                $dropTables[] = [SchemaOperation::DropTable, $this->dropTableSql($driver, $table)];
            } elseif ($change->from === null) {
                $createTables[] = [SchemaOperation::CreateTable, $this->createTableSql($driver, $table, $change->to)];
            } elseif (isset($affected[$table])) {
                $this->alterTableSql($driver, $table, $change, $alterTables);
            }

            foreach ($change->indexes as $name => [$old, $new]) {
                if ($old !== null && $change->to !== null) {
                    $dropIndexes[] = [SchemaOperation::DropIndex, $this->dropIndexSql($driver, $table, $name)];
                }
                if ($new !== null) {
                    $createIndexes[] = [SchemaOperation::CreateIndex, $this->createIndexSql($driver, $table, $name, $new)];
                }
            }
            foreach ($change->foreignKeyOperations($changes) as $name => [$old, $new]) {
                // A temporarily rebuilt constraint is absent from the structural diff.
                $affected[$table] = true;
                if ($old !== null) {
                    $dropForeignKeys[] = [SchemaOperation::DropForeignKey, $this->dropFkSql($driver, $table, $name, $change->to === null)];
                }
                if ($new !== null) {
                    $addForeignKeys[] = [SchemaOperation::AddForeignKey, $this->addFkSql($driver, $table, $name, $new)];
                }
            }
        }

        // Both sides of every reference must exist and have their final keys.
        $statements = [
            ...$dropForeignKeys, ...$dropTables, ...$dropIndexes,
            ...$createTables, ...$alterTables, ...$createIndexes, ...$addForeignKeys,
        ];
        ksort($affected, SORT_STRING);
        return [
            ...SchemaOperation::assess($driver, $statements),
            'affectedTables' => array_keys($affected),
            'compatibility' => (new SchemaCompatibilityChecker())->analyze($details),
            'manual' => $this->buildManualZones($changes),
        ];
    }

    /** @param TableDefinition $def */
    private function createTableSql(string $driver, string $table, array $def): string
    {
        $columns = $def['columns'];
        $lines = [];
        foreach ($columns as $name => $col) {
            $lines[] = $this->columnDefinition($driver, $name, $col);
        }
        $pk = $def['primaryKey'] ?? [];
        if ($pk !== []) {
            $lines[] = 'PRIMARY KEY (' . $this->joinColumns($driver, $pk) . ')';
        }
        $body = implode(', ', $lines);
        return 'CREATE TABLE IF NOT EXISTS ' . $this->quoteIdent($driver, $table) . ' (' . $body . ')';
    }

    private function dropTableSql(string $driver, string $table): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->quoteIdent($driver, $table);
    }

    /** @param list<Statement> $statements */
    private function alterTableSql(string $driver, string $table, TableChanges $change, array &$statements): void
    {
        // MySQL drops a primary key implicitly if its last column disappears before the switch.
        $alter = 'ALTER TABLE ' . $this->quoteIdent($driver, $table);
        foreach ($change->addedColumns as $name) {
            $column = $this->columnDefinition($driver, $name, $change->to['columns'][$name]);
            $statements[] = [SchemaOperation::AddColumn, $alter . ' ADD COLUMN ' . $column];
        }
        $this->diffPrimaryKeySql($driver, $table, $alter, $change, $statements);

        foreach ($change->droppedColumns as $name) {
            $guard = $driver === 'pgsql' ? ' IF EXISTS' : '';
            $statements[] = [SchemaOperation::DropColumn, "{$alter} DROP COLUMN{$guard} " . $this->quoteIdent($driver, $name)];
        }

        foreach ($change->alteredColumns as $name => $changes) {
            $to = $change->to['columns'][$name];
            if ($driver === 'mysql') {
                $column = $this->columnDefinition($driver, $name, $to);
                $statements[] = [SchemaOperation::ModifyColumn, $alter . ' MODIFY COLUMN ' . $column];
                continue;
            }

            $column = $alter . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name);
            if (isset($changes['type'])) {
                $statements[] = [SchemaOperation::ChangeType, $column . ' TYPE ' . $this->columnType($driver, $name, $to['type'])];
            }
            if (isset($changes['nullable'])) {
                $statements[] = $to['nullable']
                    ? [SchemaOperation::DropNotNull, $column . ' DROP NOT NULL']
                    : [SchemaOperation::SetNotNull, $column . ' SET NOT NULL'];
            }
            if (isset($changes['default'])) {
                $statements[] = isset($to['default'])
                    ? [SchemaOperation::SetDefault, $column . ' SET DEFAULT ' . $this->formatDefault($driver, $to['default'], $to['type'])]
                    : [SchemaOperation::DropDefault, $column . ' DROP DEFAULT'];
            }
        }
    }

    /** @param list<Statement> $statements */
    private function diffPrimaryKeySql(
        string $driver, string $table, string $alter, TableChanges $change, array &$statements,
    ): void {
        $from = $change->from['primaryKey'] ?? [];
        $to = $change->to['primaryKey'] ?? [];
        if ($from === $to) {
            return;
        }

        $operation = SchemaOperation::AddPrimaryKey;
        if ($from !== []) {
            if ($driver === 'pgsql') {
                $constraint = $this->quoteIdent($driver, $table . '_pkey');
                $statements[] = [SchemaOperation::DropPrimaryKey, "{$alter} DROP CONSTRAINT IF EXISTS {$constraint}"];
            } elseif ($to === []) {
                $statements[] = [SchemaOperation::DropPrimaryKey, $alter . ' DROP PRIMARY KEY'];
            } else {
                $operation = SchemaOperation::ReplacePrimaryKey;
                $alter .= ' DROP PRIMARY KEY,';
            }
        }
        if ($to !== []) {
            $statements[] = [$operation, $alter . ' ADD PRIMARY KEY (' . $this->joinColumns($driver, $to) . ')'];
        }
    }

    private function dropFkSql(string $driver, string $table, string $name, bool $droppingTable): string
    {
        $guard = $driver === 'pgsql' && $droppingTable ? 'IF EXISTS ' : '';
        $drop = $driver === 'mysql' ? ' DROP FOREIGN KEY ' : ' DROP CONSTRAINT IF EXISTS ';
        return 'ALTER TABLE ' . $guard . $this->quoteIdent($driver, $table) . $drop . $this->quoteIdent($driver, $name);
    }

    /** @param ForeignKeyDefinition $fk */
    private function addFkSql(string $driver, string $table, string $name, array $fk): string
    {
        $cols = $fk['columns'];
        $refTable = $fk['refTable'];
        $refCols = $fk['refColumns'];
        $sql = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
            . ' ADD CONSTRAINT ' . $this->quoteIdent($driver, $name)
            . ' FOREIGN KEY (' . $this->joinColumns($driver, $cols) . ')'
            . ' REFERENCES ' . $this->quoteIdent($driver, $refTable)
            . ' (' . $this->joinColumns($driver, $refCols) . ')';
        $onUpdate = $fk['onUpdate'] ?? null;
        if ($onUpdate !== null) {
            $sql .= ' ON UPDATE ' . $onUpdate;
        }
        $onDelete = $fk['onDelete'] ?? null;
        if ($onDelete !== null) {
            $sql .= ' ON DELETE ' . $onDelete;
        }
        return $sql;
    }

    /** @param IndexDefinition $def */
    private function createIndexSql(string $driver, string $table, string $name, array $def): string
    {
        $unique = $def['unique'] ?? false;
        $cols = $def['columns'];
        $sql = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX '
            . $this->quoteIdent($driver, $name)
            . ' ON ' . $this->quoteIdent($driver, $table)
            . ' (' . $this->joinColumns($driver, $cols) . ')';
        return $sql;
    }

    private function dropIndexSql(string $driver, string $table, string $name): string
    {
        if ($driver === 'mysql') {
            return 'DROP INDEX ' . $this->quoteIdent($driver, $name) . ' ON ' . $this->quoteIdent($driver, $table);
        }
        return 'DROP INDEX IF EXISTS ' . $this->quoteIdent($driver, $name);
    }

    private function columnType(string $driver, string $name, string $type): string
    {
        $type = trim($type);
        if ($type === '') {
            throw new \RuntimeException("Invalid column type for '{$name}': empty value");
        }
        $this->assertSafeColumnTypeFragment($driver, $type, "column type '{$name}'");
        return $type;
    }

    /** @param ColumnDefinition $col */
    private function columnDefinition(string $driver, string $name, array $col): string
    {
        $type = $this->columnType($driver, $name, $col['type']);
        $nullable = $col['nullable'];
        $default = $col['default'] ?? null;
        $sql = $this->quoteIdent($driver, $name) . ' ' . $type;
        $sql .= $nullable ? ' NULL' : ' NOT NULL';
        if ($default !== null) {
            $sql .= ' DEFAULT ' . $this->formatDefault($driver, $default, $type);
        }
        return $sql;
    }

    /** @param string[] $columns */
    private function joinColumns(string $driver, array $columns): string
    {
        return implode(', ', array_map(fn (string $c): string => $this->quoteIdent($driver, $c), $columns));
    }

    private function quoteIdent(string $driver, string $name): string
    {
        $this->assertSafeIdentifierName($name);
        return SqlIdentifiers::quoteName($driver, $name);
    }

    private function formatDefault(string $driver, mixed $default, string $type): string
    {
        if (is_array($default)) {
            return MySqlDefault::literalSql($default['literal'], $type);
        }
        $def = (string)$default;
        $this->assertSafeSqlFragment($def, 'column default');
        $outer = $this->outerExpression($driver, $def);
        if ($outer === null || ($driver === 'mysql' && preg_match('/\bON\s+UPDATE\b/i', $outer) === 1)) {
            throw new \RuntimeException('Unsafe column default in schema snapshot');
        }
        return $def;
    }

    private function assertSafeColumnTypeFragment(string $driver, string $value, string $context): void
    {
        $this->assertSafeSqlFragment($value, $context);
        if ($driver === 'mysql' && str_contains($value, '\\')) {
            throw new \RuntimeException("Unsafe {$context}: backslash escapes depend on the MySQL session mode.");
        }
        $outer = $this->outerExpression($driver, $value);
        if ($outer === null || preg_match('/\bUSING\b/i', $outer) === 1) {
            throw new \RuntimeException("Unsafe {$context} in schema snapshot");
        }
    }

    private function assertSafeSqlFragment(string $value, string $context): void
    {
        if (
            preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || str_contains($value, ';')
            || str_contains($value, '--')
            || str_contains($value, '/*')
            || str_contains($value, '*/')
        ) {
            throw new \RuntimeException("Unsafe {$context} in schema snapshot");
        }
    }

    private function assertSafeIdentifierName(string $name): void
    {
        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new \RuntimeException('Unsafe identifier in schema snapshot');
        }
    }

    /** DDL accepts one balanced expression. Only PostgreSQL has array bounds and dollar strings. */
    private function outerExpression(string $driver, string $value): ?string
    {
        $mode = $driver === 'pgsql' ? 'standard' : 'mysql';
        $code = '';
        $start = 0;
        foreach (SqlLexer::scan($value, SqlScan::Statement, $mode) as $offset => $span) {
            if ($span === SqlLexer::AMBIGUOUS || $span[0] === '#') {
                return null;
            }
            $code .= substr($value, $start, $offset - $start) . ' ';
            $start = $offset + strlen($span);
        }
        $code .= substr($value, $start);
        // Snapshots accept a narrower DDL grammar than MySQL query identifiers.
        if ($driver === 'mysql' && SqlLexicalRules::mayHaveDollarQuote($code)) {
            return null;
        }

        $outer = '';
        $stack = [];
        $length = strlen($code);
        for ($i = 0; $i < $length; ++$i) {
            $ch = $code[$i];
            if ($ch === '(' || ($ch === '[' && $driver === 'pgsql')) {
                $stack[] = $ch === '(' ? ')' : ']';
            } elseif ($ch === ')' || $ch === ']') {
                if (array_pop($stack) !== $ch) {
                    return null;
                }
                if ($stack === []) {
                    // A closing delimiter still separates adjacent keywords from a type or function.
                    $outer .= ' ';
                }
            } elseif ($stack === []) {
                if ($ch === ',' || $ch === '[') {
                    return null;
                }
                $outer .= $ch;
            }
        }
        return $stack === [] ? $outer : null;
    }

    /**
     * @param array<string, TableChanges> $changes
     * @return list<array<string,mixed>>
     */
    private function buildManualZones(array $changes): array
    {
        $manual = [];
        $hasAddTable = false;
        $hasDropTable = false;
        foreach ($changes as $table => $change) {
            if ($change->from === null) {
                $hasAddTable = true;
            }
            if ($change->to === null) {
                $hasDropTable = true;
                $manual[] = [
                    'type' => 'destructive_drop_table',
                    'message' => "Dropping table is destructive. Verify the retention and backup plan for {$table}.",
                    'table' => $table,
                ];
            }
        }

        foreach ($changes as $table => $change) {
            foreach ($change->droppedColumns as $column) {
                $manual[] = [
                    'type' => 'destructive_drop_column',
                    'message' => "Dropping column is destructive. Verify migration or archival of {$table}.{$column}.",
                    'table' => $table,
                    'column' => $column,
                ];
            }
            foreach ($change->alteredColumns as $column => $fields) {
                if (isset($fields['type'])) {
                    $manual[] = [
                        'type' => 'data_migration_required',
                        'message' => "Type change for {$table}.{$column} may require explicit data migration.",
                        'table' => $table,
                        'column' => $column,
                    ];
                }
                if (isset($fields['nullable']) && !$change->to['columns'][$column]['nullable']) {
                    $manual[] = [
                        'type' => 'backfill_required',
                        'message' => "NULL -> NOT NULL for {$table}.{$column} requires backfill before apply.",
                        'table' => $table,
                        'column' => $column,
                    ];
                }
            }
        }

        if ($hasAddTable && $hasDropTable) {
            $manual[] = [
                'type' => 'rename_table_candidate',
                'message' => 'Review the added and dropped tables for a possible rename.',
            ];
        }

        foreach ($changes as $table => $change) {
            if ($change->addedColumns !== [] && $change->droppedColumns !== []) {
                $manual[] = [
                    'type' => 'rename_column_candidate',
                    'message' => "Review the added and dropped columns in {$table} for a possible rename.",
                    'table' => $table,
                    'added' => $change->addedColumns,
                    'dropped' => $change->droppedColumns,
                ];
            }
        }

        return $manual;
    }

    /**
     * @internal The inverse SQL may need review even if it has no manual steps of its own.
     * @param array{statements:list<string>,manual:list<array<string,mixed>>,...} $up
     * @param array{statements:list<string>,manual:list<array<string,mixed>>,...} $down
     * @return RollbackPolicy
     */
    public static function rollbackPolicy(array $up, array $down): array
    {
        $reasons = [];
        if ($up['statements'] !== [] && $down['statements'] === []) {
            $reasons[] = 'Rollback SQL is empty for non-empty up migration.';
        }
        if ($up['manual'] !== []) {
            $reasons[] = 'Forward diff contains manual migration zones.';
        }
        if ($down['manual'] !== []) {
            $reasons[] = 'Rollback contains manual migration zones.';
        }
        return [
            'mode' => $reasons === [] ? 'auto' : 'manual-only',
            'reasons' => $reasons,
        ];
    }
}
