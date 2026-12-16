<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * @phpstan-import-type Snapshot from SchemaSnapshot
 * @phpstan-import-type ColumnDefinition from SchemaSnapshot
 * @phpstan-import-type IndexDefinition from SchemaSnapshot
 * @phpstan-import-type ForeignKeyDefinition from SchemaSnapshot
 * @phpstan-import-type TableDefinition from SchemaSnapshot
 */
final class SchemaSqlGenerator
{
    /**
     * @param Snapshot $from
     * @param Snapshot $to
     * @return array{
     *   statements:string[],
     *   rollback:string[],
     *   warnings:string[],
     *   manual:array<int,array<string,mixed>>,
     *   rollbackPolicy:array{mode:string,reasons:string[]},
     *   risk:array{
     *     up:array{
     *       overall:string,
     *       summary:array{safe:int,recheck:int,manual:int},
     *       steps:array<int,array{
     *         index:int,
     *         direction:string,
     *         level:string,
     *         reason:string,
     *         statement:string
     *       }>
     *     },
     *     down:array{
     *       overall:string,
     *       summary:array{safe:int,recheck:int,manual:int},
     *       steps:array<int,array{
     *         index:int,
     *         direction:string,
     *         level:string,
     *         reason:string,
     *         statement:string
     *       }>
     *     }
     *   },
     *   idempotent:bool,
     *   idempotencyWarnings:string[]
     * }
     */
    public function generate(array $from, array $to): array
    {
        [$statements, $warnings] = $this->generateStatements($from, $to);
        [$rollback, $rollbackWarnings] = $this->generateStatements($to, $from);
        $manual = $this->buildManualZones($from, $to);
        $rollbackPolicy = $this->buildRollbackPolicy($statements, $rollback, $manual, $rollbackWarnings);
        $risk = $this->classifySqlRisk($statements, $rollback);
        $idempotency = $this->analyzeIdempotency($statements);

        return [
            'statements' => $statements,
            'rollback' => $rollback,
            'warnings' => array_values(array_unique(array_merge($warnings, $rollbackWarnings))),
            'manual' => $manual,
            'rollbackPolicy' => $rollbackPolicy,
            'risk' => $risk,
            'idempotent' => $idempotency['idempotent'],
            'idempotencyWarnings' => $idempotency['warnings'],
        ];
    }

    /**
     * @param Snapshot $from
     * @param Snapshot $to
     * @return array{0:string[],1:string[]}
     */
    private function generateStatements(array $from, array $to): array
    {
        $driver = (string)($to['driver'] ?? $from['driver'] ?? '');
        if (!in_array($driver, ['pgsql', 'mysql'], true)) {
            return [[], ['Unsupported driver for SQL diff: ' . ($driver !== '' ? $driver : 'unknown')]];
        }

        $fromTables = $from['tables'];
        $toTables = $to['tables'];

        $statements = [];
        $warnings = [];

        $fromNames = array_keys($fromTables);
        $toNames = array_keys($toTables);
        sort($fromNames);
        sort($toNames);

        $addTables = array_values(array_diff($toNames, $fromNames));
        $dropTables = array_values(array_diff($fromNames, $toNames));
        $commonTables = array_values(array_intersect($fromNames, $toNames));

        foreach ($dropTables as $table) {
            $statements[] = $this->dropTableSql($driver, $table);
        }

        foreach ($addTables as $table) {
            $def = $toTables[$table];
            $statements[] = $this->createTableSql($driver, $table, $def);
        }

        foreach ($commonTables as $table) {
            $fromTable = $fromTables[$table];
            $toTable = $toTables[$table];

            $this->diffColumnsSql($driver, $table, $fromTable, $toTable, $statements);
            $this->diffPrimaryKeySql($driver, $table, $fromTable, $toTable, $statements, $warnings);
            $this->diffIndexesSql($driver, $table, $fromTable, $toTable, $statements);
            $this->diffForeignKeysSql($driver, $table, $fromTable, $toTable, $statements);
        }

        return [$statements, $warnings];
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

    /**
     * @param TableDefinition $fromTable
     * @param TableDefinition $toTable
     * @param string[] $statements
     */
    private function diffColumnsSql(string $driver, string $table, array $fromTable, array $toTable, array &$statements): void
    {
        $fromCols = $fromTable['columns'];
        $toCols = $toTable['columns'];
        $fromNames = array_keys($fromCols);
        $toNames = array_keys($toCols);
        sort($fromNames);
        sort($toNames);

        foreach (array_diff($fromNames, $toNames) as $name) {
            if ($driver === 'pgsql') {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' DROP COLUMN IF EXISTS ' . $this->quoteIdent($driver, $name);
            } else {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' DROP COLUMN ' . $this->quoteIdent($driver, $name);
            }
        }
        foreach (array_diff($toNames, $fromNames) as $name) {
            $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' ADD COLUMN ' . $this->columnDefinition($driver, $name, $toCols[$name]);
        }

        foreach (array_intersect($fromNames, $toNames) as $name) {
            $from = $fromCols[$name];
            $to = $toCols[$name];

            if ($driver === 'mysql') {
                $change = $from['type'] !== $to['type']
                    || $from['nullable'] !== $to['nullable']
                    || ($from['default'] ?? null) !== ($to['default'] ?? null);
                if ($change) {
                    $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                        . ' MODIFY COLUMN ' . $this->columnDefinition($driver, $name, $to);
                }
                continue;
            }

            if ($from['type'] !== $to['type']) {
                $type = trim($to['type']);
                if ($type === '') {
                    throw new \RuntimeException("Invalid column type for '{$name}': empty value");
                }
                $this->assertSafeColumnTypeFragment($type, "column type '{$name}'");
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name)
                    . ' TYPE ' . $type;
            }
            if ($from['nullable'] !== $to['nullable']) {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' ALTER COLUMN ' . $this->quoteIdent($driver, $name)
                    . ($to['nullable'] ? ' DROP NOT NULL' : ' SET NOT NULL');
            }
            if (($from['default'] ?? null) !== ($to['default'] ?? null)) {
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

    /**
     * @param TableDefinition $fromTable
     * @param TableDefinition $toTable
     * @param string[] $statements
     * @param string[] $warnings
     */
    private function diffPrimaryKeySql(string $driver, string $table, array $fromTable, array $toTable, array &$statements, array &$warnings): void
    {
        $from = $fromTable['primaryKey'] ?? [];
        $to = $toTable['primaryKey'] ?? [];
        $fromKey = implode(',', $from);
        $toKey = implode(',', $to);
        if ($fromKey === $toKey) {
            return;
        }

        if ($driver === 'pgsql') {
            $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                . ' DROP CONSTRAINT IF EXISTS ' . $this->quoteIdent($driver, $table . '_pkey');
            if ($to !== []) {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' ADD PRIMARY KEY (' . $this->joinColumns($driver, $to) . ')';
            }
            return;
        }

        if ($driver === 'mysql') {
            if ($to === []) {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table) . ' DROP PRIMARY KEY';
                return;
            }
            $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                . ' DROP PRIMARY KEY, ADD PRIMARY KEY (' . $this->joinColumns($driver, $to) . ')';
            return;
        }

        $warnings[] = 'Primary key diff not supported for driver: ' . $driver;
    }

    /**
     * @param TableDefinition $fromTable
     * @param TableDefinition $toTable
     * @param string[] $statements
     */
    private function diffIndexesSql(string $driver, string $table, array $fromTable, array $toTable, array &$statements): void
    {
        $from = $fromTable['indexes'] ?? [];
        $to = $toTable['indexes'] ?? [];
        $fromNames = array_keys($from);
        $toNames = array_keys($to);
        sort($fromNames);
        sort($toNames);

        foreach (array_diff($fromNames, $toNames) as $name) {
            $statements[] = $this->dropIndexSql($driver, $table, $name);
        }
        foreach (array_diff($toNames, $fromNames) as $name) {
            $statements[] = $this->createIndexSql($driver, $table, $name, $to[$name]);
        }
        foreach (array_intersect($fromNames, $toNames) as $name) {
            $a = $from[$name];
            $b = $to[$name];
            if ($a['columns'] !== $b['columns'] || ($a['unique'] ?? false) !== ($b['unique'] ?? false)) {
                $statements[] = $this->dropIndexSql($driver, $table, $name);
                $statements[] = $this->createIndexSql($driver, $table, $name, $b);
            }
        }
    }

    /**
     * @param TableDefinition $fromTable
     * @param TableDefinition $toTable
     * @param string[] $statements
     */
    private function diffForeignKeysSql(string $driver, string $table, array $fromTable, array $toTable, array &$statements): void
    {
        $from = $fromTable['foreignKeys'] ?? [];
        $to = $toTable['foreignKeys'] ?? [];
        $fromNames = array_keys($from);
        $toNames = array_keys($to);
        sort($fromNames);
        sort($toNames);

        foreach (array_diff($fromNames, $toNames) as $name) {
            if ($driver === 'mysql') {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' DROP FOREIGN KEY ' . $this->quoteIdent($driver, $name);
            } else {
                $statements[] = 'ALTER TABLE ' . $this->quoteIdent($driver, $table)
                    . ' DROP CONSTRAINT IF EXISTS ' . $this->quoteIdent($driver, $name);
            }
        }
        foreach (array_diff($toNames, $fromNames) as $name) {
            $statements[] = $this->addFkSql($driver, $table, $name, $to[$name]);
        }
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
            . ' REFERENCES ' . $this->quoteIdent($driver, (string)$refTable)
            . ' (' . $this->joinColumns($driver, $refCols) . ')';
        $onUpdate = $this->normalizeFkAction($fk['onUpdate'] ?? null, 'ON UPDATE');
        if ($onUpdate !== null) {
            $sql .= ' ON UPDATE ' . $onUpdate;
        }
        $onDelete = $this->normalizeFkAction($fk['onDelete'] ?? null, 'ON DELETE');
        if ($onDelete !== null) {
            $sql .= ' ON DELETE ' . $onDelete;
        }
        return $sql;
    }

    /** @param IndexDefinition $def */
    private function createIndexSql(string $driver, string $table, string $name, array $def): string
    {
        $unique = !empty($def['unique']);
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
        $this->assertSafeColumnTypeFragment($type, "column type '{$name}'");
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
        if ($driver === 'mysql') {
            return '`' . str_replace('`', '``', $name) . '`';
        }
        return '"' . str_replace('"', '""', $name) . '"';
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
            if ($upper === 'CURRENT_TIMESTAMP' || $upper === 'NOW()' || $upper === 'CURRENT_DATE') {
                $this->assertSafeDefaultRawFragment($driver, $def, 'column default');
                return $def;
            }
            if (str_contains($def, '(') && str_contains($def, ')')) {
                $this->assertSafeDefaultRawFragment($driver, $def, 'column default');
                return $def;
            }
            if (str_starts_with($def, "'") && str_ends_with($def, "'")) {
                $this->assertSafeDefaultRawFragment($driver, $def, 'column default');
                return $def;
            }
            return "'" . str_replace("'", "''", $def) . "'";
        }
        $this->assertSafeDefaultRawFragment($driver, $def, 'column default');
        return $def;
    }

    private function normalizeFkAction(mixed $value, string $context): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }
        $this->assertSafeSqlFragment($raw, "foreign key {$context}");

        $normalized = strtoupper((string)preg_replace('/\s+/', ' ', $raw));
        if (!in_array($normalized, ['NO ACTION', 'RESTRICT', 'CASCADE', 'SET NULL', 'SET DEFAULT'], true)) {
            throw new \RuntimeException("Unsupported foreign key {$context} action '{$raw}'");
        }

        return $normalized;
    }

    private function assertSafeColumnTypeFragment(string $value, string $context): void
    {
        $this->assertSafeSqlFragment($value, $context);
        if ($this->containsTopLevelComma($value)) {
            throw new \RuntimeException("Unsafe {$context} in schema snapshot");
        }
        if ($this->containsTopLevelKeyword($value, 'USING')) {
            throw new \RuntimeException("Unsafe {$context} in schema snapshot");
        }
    }

    private function assertSafeDefaultRawFragment(string $driver, string $value, string $context): void
    {
        if ($this->containsTopLevelComma($value)) {
            throw new \RuntimeException("Unsafe {$context} in schema snapshot");
        }
        if ($driver === 'mysql' && $this->containsTopLevelKeywordSequence($value, ['ON', 'UPDATE'])) {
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

    private function containsTopLevelComma(string $value): bool
    {
        return str_contains($this->extractTopLevelSql($value), ',');
    }

    private function containsTopLevelKeyword(string $value, string $keyword): bool
    {
        return preg_match('/\b' . preg_quote($keyword, '/') . '\b/i', $this->extractTopLevelSql($value)) === 1;
    }

    /**
     * @param string[] $keywords
     */
    private function containsTopLevelKeywordSequence(string $value, array $keywords): bool
    {
        $joined = implode('\s+', array_map(
            static fn (string $k): string => preg_quote($k, '/'),
            $keywords
        ));
        if ($joined === '') {
            return false;
        }
        return preg_match('/\b' . $joined . '\b/i', $this->extractTopLevelSql($value)) === 1;
    }

    private function extractTopLevelSql(string $value): string
    {
        $length = strlen($value);
        $out = '';
        $parenDepth = 0;
        $bracketDepth = 0;
        $dollarTag = null;

        for ($i = 0; $i < $length; $i++) {
            if ($dollarTag !== null) {
                $tagLen = strlen($dollarTag);
                if ($tagLen > 0 && substr($value, $i, $tagLen) === $dollarTag) {
                    $i += $tagLen - 1;
                    $dollarTag = null;
                }
                continue;
            }

            $ch = $value[$i];

            if ($ch === "'") {
                $i = $this->skipQuotedLiteral($value, $i, "'", "''");
                continue;
            }
            if ($ch === '"') {
                $i = $this->skipQuotedLiteral($value, $i, '"', '""');
                continue;
            }
            if ($ch === '`') {
                $i = $this->skipQuotedLiteral($value, $i, '`', '``');
                continue;
            }
            if ($ch === '$') {
                $tag = $this->matchDollarQuoteTag($value, $i);
                if ($tag !== null) {
                    $dollarTag = $tag;
                    $i += strlen($tag) - 1;
                    continue;
                }
            }

            if ($ch === '(') {
                $parenDepth++;
                continue;
            }
            if ($ch === ')') {
                if ($parenDepth > 0) {
                    $parenDepth--;
                }
                continue;
            }
            if ($ch === '[') {
                $bracketDepth++;
                continue;
            }
            if ($ch === ']') {
                if ($bracketDepth > 0) {
                    $bracketDepth--;
                }
                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0) {
                $out .= $ch;
            }
        }

        return $out;
    }

    private function skipQuotedLiteral(string $value, int $offset, string $quote, string $escapedQuote): int
    {
        $length = strlen($value);
        for ($i = $offset + 1; $i < $length; $i++) {
            if (substr($value, $i, strlen($escapedQuote)) === $escapedQuote) {
                $i += strlen($escapedQuote) - 1;
                continue;
            }
            if ($value[$i] === $quote) {
                return $i;
            }
        }

        return $length - 1;
    }

    private function matchDollarQuoteTag(string $value, int $offset): ?string
    {
        if (substr($value, $offset, 2) === '$$') {
            return '$$';
        }

        if (preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\$/', substr($value, $offset), $m) === 1) {
            return $m[0];
        }

        return null;
    }

    /**
     * @param Snapshot $from
     * @param Snapshot $to
     * @return array<int,array<string,mixed>>
     */
    private function buildManualZones(array $from, array $to): array
    {
        $details = (new SchemaDiffer())->diff($from, $to)['details'];
        $manual = [];

        $hasAddTable = false;
        $hasDropTable = false;
        $addedColumnsByTable = [];
        $droppedColumnsByTable = [];

        foreach ($details as $detail) {
            $op = (string)($detail['op'] ?? '');
            if ($op === 'add_table') {
                $hasAddTable = true;
                continue;
            }
            if ($op === 'drop_table') {
                $hasDropTable = true;
                $manual[] = [
                    'type' => 'destructive_drop_table',
                    'message' => 'Dropping table is destructive; verify data retention/backup plan.',
                    'table' => (string)($detail['table'] ?? ''),
                ];
                continue;
            }
            if ($op === 'add_column') {
                $table = (string)($detail['table'] ?? '');
                $column = (string)($detail['column'] ?? '');
                $addedColumnsByTable[$table][] = $column;
                continue;
            }
            if ($op === 'drop_column') {
                $table = (string)($detail['table'] ?? '');
                $column = (string)($detail['column'] ?? '');
                $droppedColumnsByTable[$table][] = $column;
                $manual[] = [
                    'type' => 'destructive_drop_column',
                    'message' => 'Dropping column is destructive; verify data migration or archival.',
                    'table' => $table,
                    'column' => $column,
                ];
                continue;
            }
            if ($op === 'alter_column') {
                $table = (string)($detail['table'] ?? '');
                $column = (string)($detail['column'] ?? '');
                $field = (string)($detail['field'] ?? '');
                if ($field === 'type') {
                    $manual[] = [
                        'type' => 'data_migration_required',
                        'message' => "Type change for {$table}.{$column} may require explicit data migration.",
                        'table' => $table,
                        'column' => $column,
                    ];
                } elseif ($field === 'nullable' && ($detail['from'] ?? null) === true && ($detail['to'] ?? null) === false) {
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

        foreach ($addedColumnsByTable as $table => $addedColumns) {
            $droppedColumns = $droppedColumnsByTable[$table] ?? [];
            if ($droppedColumns !== []) {
                $manual[] = [
                    'type' => 'rename_column_candidate',
                    'message' => "Detected add+drop columns in {$table}; possible column rename requires manual migration.",
                    'table' => $table,
                    'added' => array_values(array_unique($addedColumns)),
                    'dropped' => array_values(array_unique($droppedColumns)),
                ];
            }
        }

        return $manual;
    }

    /**
     * @param string[] $statements
     * @return array{idempotent:bool,warnings:string[]}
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
     * @param string[] $up
     * @param string[] $down
     * @return array{
     *   up:array{
     *     overall:string,
     *     summary:array{safe:int,recheck:int,manual:int},
     *     steps:array<int,array{
     *       index:int,
     *       direction:string,
     *       level:string,
     *       reason:string,
     *       statement:string
     *     }>
     *   },
     *   down:array{
     *     overall:string,
     *     summary:array{safe:int,recheck:int,manual:int},
     *     steps:array<int,array{
     *       index:int,
     *       direction:string,
     *       level:string,
     *       reason:string,
     *       statement:string
     *     }>
     *   }
     * }
     */
    private function classifySqlRisk(array $up, array $down): array
    {
        return [
            'up' => $this->classifySqlRiskDirection($up, 'up'),
            'down' => $this->classifySqlRiskDirection($down, 'down'),
        ];
    }

    /**
     * @param string[] $statements
     * @return array{
     *   overall:string,
     *   summary:array{safe:int,recheck:int,manual:int},
     *   steps:array<int,array{
     *     index:int,
     *     direction:string,
     *     level:string,
     *     reason:string,
     *     statement:string
     *   }>
     * }
     */
    private function classifySqlRiskDirection(array $statements, string $direction): array
    {
        $steps = [];
        $summary = [
            'safe' => 0,
            'recheck' => 0,
            'manual' => 0,
        ];
        $overallRank = 0;
        $rankMap = [
            'safe' => 0,
            'recheck' => 1,
            'manual' => 2,
        ];

        foreach ($statements as $index => $statement) {
            $risk = $this->classifySqlStatementRisk($statement);
            $level = $risk['level'];
            $summary[$level]++;
            $rank = $rankMap[$level] ?? 0;
            if ($rank > $overallRank) {
                $overallRank = $rank;
            }
            $steps[] = [
                'index' => $index + 1,
                'direction' => $direction,
                'level' => $level,
                'reason' => $risk['reason'],
                'statement' => trim($statement),
            ];
        }

        $overall = 'safe';
        if ($overallRank === 2) {
            $overall = 'manual';
        } elseif ($overallRank === 1) {
            $overall = 'recheck';
        }

        return [
            'overall' => $overall,
            'summary' => $summary,
            'steps' => $steps,
        ];
    }

    /**
     * @return array{level:string,reason:string}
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
     * @param string[] $rollbackWarnings
     * @return array{mode:string,reasons:string[]}
     */
    private function buildRollbackPolicy(
        array $up,
        array $down,
        array $manualForward,
        array $rollbackWarnings
    ): array {
        $reasons = [];
        if ($up !== [] && $down === []) {
            $reasons[] = 'Rollback SQL is empty for non-empty up migration.';
        }
        if ($manualForward !== []) {
            $reasons[] = 'Forward diff contains manual migration zones.';
        }
        if ($rollbackWarnings !== []) {
            $reasons[] = 'Rollback generation contains warnings.';
        }

        $reasons = array_values(array_unique($reasons));
        return [
            'mode' => $reasons === [] ? 'auto' : 'manual-only',
            'reasons' => $reasons,
        ];
    }
}
