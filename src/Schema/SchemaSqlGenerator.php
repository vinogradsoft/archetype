<?php
declare(strict_types=1);

namespace Archetype\Schema;

use Archetype\Sql\SqlIdentifiers;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlScan;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 * @phpstan-import-type TableDefinition from SchemaSnapshot
 * @phpstan-type DirectionRisk array{
 *   overall:string,
 *   summary:array{safe:int,recheck:int,manual:int},
 *   steps:list<array{index:int,direction:string,level:string,reason:string,statement:string}>
 * }
 * @phpstan-type SqlDiff array{
 *   driver:'pgsql'|'mysql',
 *   schema:string,
 *   statements:list<string>,
 *   rollback:list<string>,
 *   manual:list<array<string,mixed>>,
 *   rollbackPolicy:array{mode:'auto'|'manual-only',reasons:list<string>},
 *   risk:array{up:DirectionRisk,down:DirectionRisk},
 *   idempotent:bool,
 *   idempotencyWarnings:list<string>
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
        return $this->generateWithChanges($from, $to, $driver, $schema)[0];
    }

    /**
     * @internal Reuse the structural comparison when apply also needs a compatibility report.
     * @param Snapshot $from
     * @param Snapshot $to
     * @return array{SqlDiff, array<string, TableChanges>}
     */
    public function generateWithChanges(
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
        $statements = $this->generateStatements($driver, $changes);
        $rollback = $this->generateStatements($driver, array_map(static fn(TableChanges $table) => $table->reversed(), $changes));
        $manual = $this->buildManualZones($changes);
        $rollbackPolicy = $this->buildRollbackPolicy($statements, $rollback, $manual);
        $sql = [
            'driver' => $driver,
            'schema' => $schema,
            'statements' => $statements,
            'rollback' => $rollback,
            'manual' => $manual,
            'rollbackPolicy' => $rollbackPolicy,
            ...$this->assessStatements($statements, $rollback),
        ];
        return [$sql, $changes];
    }

    /**
     * @internal Recompute the same assessment when validating a saved migration.
     * @param list<string> $up
     * @param list<string> $down
     * @return array{risk:array{up:DirectionRisk,down:DirectionRisk},idempotent:bool,idempotencyWarnings:list<string>}
     */
    public function assessStatements(array $up, array $down): array
    {
        $idempotency = $this->analyzeIdempotency($up);
        return [
            'risk' => [
                'up' => $this->classifySqlRiskDirection($up, 'up'),
                'down' => $this->classifySqlRiskDirection($down, 'down'),
            ],
            'idempotent' => $idempotency['idempotent'],
            'idempotencyWarnings' => $idempotency['warnings'],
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
     * @return list<string>
     */
    private function generateStatements(string $driver, array $changes): array
    {
        $dropForeignKeys = $dropTables = $dropIndexes = [];
        $createTables = $alterTables = $createIndexes = $addForeignKeys = [];

        foreach ($changes as $table => $change) {
            if ($change->to === null) {
                $dropTables[] = $this->dropTableSql($driver, $table);
            } elseif ($change->from === null) {
                $createTables[] = $this->createTableSql($driver, $table, $change->to);
            } else {
                $this->alterTableSql($driver, $table, $change, $alterTables);
            }

            foreach ($change->indexes as $name => [$old, $new]) {
                if ($old !== null && $change->to !== null) {
                    $dropIndexes[] = $this->dropIndexSql($driver, $table, $name);
                }
                if ($new !== null) {
                    $createIndexes[] = $this->createIndexSql($driver, $table, $name, $new);
                }
            }
            foreach ($change->foreignKeyOperations($changes) as $name => [$old, $new]) {
                if ($old !== null) {
                    $dropForeignKeys[] = $this->dropFkSql($driver, $table, $name, $change->to === null);
                }
                if ($new !== null) {
                    $addForeignKeys[] = $this->addFkSql($driver, $table, $name, $new);
                }
            }
        }

        // Both sides of every reference must exist and have their final keys.
        return [
            ...$dropForeignKeys, ...$dropTables, ...$dropIndexes,
            ...$createTables, ...$alterTables, ...$createIndexes, ...$addForeignKeys,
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

    /** @param list<string> $statements */
    private function alterTableSql(string $driver, string $table, TableChanges $change, array &$statements): void
    {
        // Add any replacement columns first. MySQL drops the primary key
        // implicitly if its last column disappears before the switch.
        foreach ($change->addedColumns as $name) {
            $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' ADD COLUMN ' . $this->columnDefinition($driver, $name, $change->to['columns'][$name]);
        }

        $this->diffPrimaryKeySql($driver, $table, $change, $statements);

        foreach ($change->droppedColumns as $name) {
            if ($driver === 'pgsql') {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' DROP COLUMN IF EXISTS ' . $this->quoteIdent($driver, $name);
            } else {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' DROP COLUMN ' . $this->quoteIdent($driver, $name);
            }
        }

        foreach ($change->alteredColumns as $name => $changes) {
            $to = $change->to['columns'][$name];
            if ($driver === 'mysql') {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' MODIFY COLUMN ' . $this->columnDefinition($driver, $name, $to);
                continue;
            }

            if (isset($changes['type'])) {
                $type = trim($to['type']);
                if ($type === '') {
                    throw new \RuntimeException("Invalid column type for '{$name}': empty value");
                }
                $this->assertSafeColumnTypeFragment($driver, $type, "column type '{$name}'");
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name)
                    . ' TYPE ' . $type;
            }
            if (isset($changes['nullable'])) {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name)
                    . ($to['nullable'] ? ' DROP NOT NULL' : ' SET NOT NULL');
            }
            if (isset($changes['default'])) {
                if (($to['default'] ?? null) === null) {
                    $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                        . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name) . ' DROP DEFAULT';
                } else {
                    $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                        . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name)
                        . ' SET DEFAULT ' . $this->formatDefault($driver, $to['default']);
                }
            }
        }
    }

    /** @param list<string> $statements */
    private function diffPrimaryKeySql(string $driver, string $table, TableChanges $change, array &$statements): void
    {
        $from = $change->from['primaryKey'] ?? [];
        $to = $change->to['primaryKey'] ?? [];
        if ($from === $to) {
            return;
        }

        $alter = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' ';
        if ($from !== []) {
            if ($driver === 'pgsql') {
                $statements[] = $alter . 'DROP CONSTRAINT IF EXISTS ' . $this->quoteIdent($driver, $table . '_pkey');
            } elseif ($to === []) {
                $statements[] = $alter . 'DROP PRIMARY KEY';
            } else {
                $alter .= 'DROP PRIMARY KEY, ';
            }
        }
        if ($to !== []) {
            $statements[] = $alter . 'ADD PRIMARY KEY (' . $this->joinColumns($driver, $to) . ')';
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

    /** @param ColumnDefinition $col */
    private function columnDefinition(string $driver, string $name, array $col): string
    {
        $type = trim($col['type']);
        if ($type === '') {
            throw new \RuntimeException("Invalid column type for '{$name}': empty value");
        }
        $this->assertSafeColumnTypeFragment($driver, $type, "column type '{$name}'");
        $nullable = $col['nullable'];
        $default = $col['default'] ?? null;
        $sql = $this->quoteIdent($driver, $name) . ' ' . $type;
        $sql .= $nullable ? ' NULL' : ' NOT NULL';
        if ($default !== null) {
            $sql .= ' DEFAULT ' . $this->formatDefault($driver, $default);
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

    private function formatDefault(string $driver, mixed $default): string
    {
        if ($default === null) {
            return 'NULL';
        }
        if (is_numeric($default)) {
            return (string)$default;
        }
        $def = (string)$default;
        $this->assertSafeSqlFragment($def, 'column default');
        if ($driver === 'mysql') {
            $upper = strtoupper($def);
            if (!in_array($upper, ['CURRENT_TIMESTAMP', 'NOW()', 'CURRENT_DATE'], true)
                && !(str_contains($def, '(') && str_contains($def, ')'))
                && !(str_starts_with($def, "'") && str_ends_with($def, "'"))) {
                return "'" . str_replace("'", "''", $def) . "'";
            }
        }
        $outer = $this->outerExpression($driver, $def);
        if ($outer === null || ($driver === 'mysql' && preg_match('/\bON\s+UPDATE\b/i', $outer) === 1)) {
            throw new \RuntimeException('Unsafe column default in schema snapshot');
        }
        return $def;
    }

    private function assertSafeColumnTypeFragment(string $driver, string $value, string $context): void
    {
        $this->assertSafeSqlFragment($value, $context);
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
            if ($span === SqlLexer::AMBIGUOUS || $span[0] === '#'
                || ($driver === 'mysql' && $span[0] === '$')) {
                return null;
            }
            $code .= substr($value, $start, $offset - $start) . ' ';
            $start = $offset + strlen($span);
        }
        $code .= substr($value, $start);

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
                    'message' => 'Dropping table is destructive; verify data retention/backup plan.',
                    'table' => $table,
                ];
            }
        }

        foreach ($changes as $table => $change) {
            foreach ($change->droppedColumns as $column) {
                $manual[] = [
                    'type' => 'destructive_drop_column',
                    'message' => 'Dropping column is destructive; verify data migration or archival.',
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
                'message' => 'Detected add+drop tables; possible table rename requires manual migration.',
            ];
        }

        foreach ($changes as $table => $change) {
            if ($change->addedColumns !== [] && $change->droppedColumns !== []) {
                $manual[] = [
                    'type' => 'rename_column_candidate',
                    'message' => "Detected add+drop columns in {$table}; possible column rename requires manual migration.",
                    'table' => $table,
                    'added' => $change->addedColumns,
                    'dropped' => $change->droppedColumns,
                ];
            }
        }

        return $manual;
    }

    /**
     * @param list<string> $statements
     * @return array{idempotent:bool,warnings:list<string>}
     */
    private function analyzeIdempotency(array $statements): array
    {
        $warnings = [];
        foreach ($statements as $index => $statement) {
            if ($this->statementIsIdempotent($statement)) {
                continue;
            }
            $warnings[] = sprintf(
                'Statement #%d is not idempotent: %s',
                $index + 1,
                trim($statement)
            );
        }

        return [
            'idempotent' => $warnings === [],
            'warnings' => $warnings,
        ];
    }

    private function statementIsIdempotent(string $statement): bool
    {
        $sql = strtoupper(trim($statement));

        if (str_starts_with($sql, 'CREATE TABLE IF NOT EXISTS ')) {
            return true;
        }
        if (str_starts_with($sql, 'DROP TABLE IF EXISTS ')) {
            return true;
        }
        if (str_starts_with($sql, 'DROP INDEX IF EXISTS ')) {
            return true;
        }
        if (preg_match('/^ALTER TABLE .+ DROP COLUMN IF EXISTS .+$/', $sql) === 1) {
            return true;
        }
        if (preg_match('/^ALTER TABLE .+ DROP CONSTRAINT IF EXISTS .+$/', $sql) === 1) {
            return true;
        }
        if (preg_match('/^ALTER TABLE .+ DROP CONSTRAINT IF EXISTS .+_PKEY$/', $sql) === 1) {
            return true;
        }

        return false;
    }

    /**
     * @param list<string> $statements
     * @return DirectionRisk
     */
    private function classifySqlRiskDirection(array $statements, string $direction): array
    {
        $steps = [];
        $summary = [
            'safe' => 0,
            'recheck' => 0,
            'manual' => 0,
        ];

        foreach ($statements as $index => $statement) {
            $risk = $this->classifySqlStatementRisk($statement);
            $level = $risk['level'];
            $summary[$level]++;
            $steps[] = [
                'index' => $index + 1,
                'direction' => $direction,
                'level' => $level,
                'reason' => $risk['reason'],
                'statement' => trim($statement),
            ];
        }

        return [
            'overall' => $summary['manual'] > 0 ? 'manual' : ($summary['recheck'] > 0 ? 'recheck' : 'safe'),
            'summary' => $summary,
            'steps' => $steps,
        ];
    }

    /**
     * @return array{level:'safe'|'recheck'|'manual',reason:string}
     */
    private function classifySqlStatementRisk(string $statement): array
    {
        $sql = strtoupper(trim($statement));

        if (str_starts_with($sql, 'DROP TABLE ')) {
            return [
                'level' => 'manual',
                'reason' => 'Destructive table drop requires manual validation.',
            ];
        }

        if (preg_match('/^ALTER TABLE .+ DROP COLUMN( IF EXISTS)? .+$/', $sql) === 1) {
            return [
                'level' => 'manual',
                'reason' => 'Destructive column drop requires manual validation.',
            ];
        }

        if (preg_match('/^ALTER TABLE .+ ALTER COLUMN .+ TYPE .+$/', $sql) === 1) {
            return [
                'level' => 'manual',
                'reason' => 'Column type change may require explicit data migration.',
            ];
        }

        if (preg_match('/^ALTER TABLE .+ MODIFY COLUMN .+$/', $sql) === 1) {
            return [
                'level' => 'manual',
                'reason' => 'Column modify may require backfill and manual checks.',
            ];
        }

        if (preg_match('/^ALTER TABLE .+ ALTER COLUMN .+ SET NOT NULL$/', $sql) === 1) {
            return [
                'level' => 'manual',
                'reason' => 'NOT NULL tighten requires backfill validation.',
            ];
        }

        if (
            str_starts_with($sql, 'CREATE INDEX ')
            || str_starts_with($sql, 'CREATE UNIQUE INDEX ')
            || str_starts_with($sql, 'DROP INDEX ')
            || str_contains($sql, 'ADD CONSTRAINT')
            || str_contains($sql, 'DROP CONSTRAINT')
            || str_starts_with($sql, 'ALTER TABLE ') && str_contains($sql, ' ADD COLUMN ')
            || str_starts_with($sql, 'ALTER TABLE ') && str_contains($sql, ' DROP PRIMARY KEY')
            || str_starts_with($sql, 'ALTER TABLE ') && str_contains($sql, ' ADD PRIMARY KEY')
        ) {
            return [
                'level' => 'recheck',
                'reason' => 'Schema operation may affect locks/performance; verify in maintenance window.',
            ];
        }

        if ($this->statementIsIdempotent($statement)) {
            return [
                'level' => 'safe',
                'reason' => 'Idempotent guarded DDL statement.',
            ];
        }

        return [
            'level' => 'recheck',
            'reason' => 'Non-idempotent statement requires additional review.',
        ];
    }

    /**
     * @param string[] $up
     * @param string[] $down
     * @param array<int,array<string,mixed>> $manualForward
     * @return array{mode:'auto'|'manual-only',reasons:list<string>}
     */
    private function buildRollbackPolicy(array $up, array $down, array $manualForward): array
    {
        $reasons = [];
        if ($up !== [] && $down === []) {
            $reasons[] = 'Rollback SQL is empty for non-empty up migration.';
        }
        if ($manualForward !== []) {
            $reasons[] = 'Forward diff contains manual migration zones.';
        }
        return [
            'mode' => $reasons === [] ? 'auto' : 'manual-only',
            'reasons' => $reasons,
        ];
    }
}
