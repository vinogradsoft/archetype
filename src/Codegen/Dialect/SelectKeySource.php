<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlKeywords;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlScan;

/** @internal A scoped key needs either a known session value or one filterable row source. */
final class SelectKeySource
{
    /**
     * A table-free expression does not consume the mapper's filter arguments.
     * @return list<string>|null Allowed dialects, [] for a portable scalar, null for a single table.
     */
    public static function resolve(
        string $sql, ?SqlDialect $target, ?string $tenant, ?string $deleted, ?string $filter,
    ): ?array {
        $modes = $target === null
            ? SqlLexicalRules::distinctModes($sql . "\n" . $filter, SqlLexicalRules::MODES) : [$target->lexerMode()];
        $dialects = null;
        foreach ($modes as $index => $mode) {
            $dialect = $target ?? match ($mode) {
                'standard' => SqlDialect::PgSql,
                'mysql' => SqlDialect::MySql,
                'sqlite' => SqlDialect::Sqlite,
            };
            $body = SqlBoundaries::statementBody(SqlGrammar::specializeSql($sql, $dialect), $mode);
            // DML tokens expose nested subqueries, including those in a projection without an outer FROM.
            $tokens = iterator_to_array(SqlLexer::scan($body, SqlScan::Dml, $mode), false);
            if (in_array(SqlLexer::AMBIGUOUS, $tokens, true)) {
                throw new \RuntimeException("Ambiguous {$mode} SQL");
            }
            $allowed = self::scalar($tokens);
            if ($allowed === null) {
                $source = self::table($tokens);
                foreach ([$tenant, $deleted] as $column) {
                    if ($column !== null && str_contains($column, '.')) {
                        self::qualifier(strtoupper(explode('.', $column)[0]), $source);
                    }
                }
                if ($filter !== null) {
                    $condition = SqlGrammar::specializeSql($filter, $dialect);
                    // A trailing clause would absorb the next policy instead of filtering rows.
                    $positions = SqlBoundaries::clausePositions($condition, $mode, 'globalFilter');
                    if ($positions['where'] !== null || SqlBoundaries::endOfWhere($positions) !== null) {
                        throw new \RuntimeException('Expected a single globalFilter predicate');
                    }
                    self::checkExpressions(iterator_to_array(SqlLexer::scan($condition, SqlScan::Dml, $mode), false), 0, $source);
                }
            } elseif ($target !== null && $allowed !== [] && !in_array($target->value, $allowed, true)) {
                throw new \RuntimeException("Connection function is not supported by dialect '{$target->value}'");
            }
            if ($index > 0 && $allowed !== $dialects) {
                throw new \RuntimeException('The row source depends on the dialect. Specify --dialect');
            }
            $dialects = $allowed;
        }
        return $dialects;
    }

    /**
     * @param list<string> $tokens
     * @return list<string>|null
     */
    private static function scalar(array $tokens): ?array
    {
        $size = count($tokens);
        if ($size >= 4 && $tokens[$size - 2] === 'AS' && SqlLexer::identifier($tokens[$size - 1]) !== null) {
            array_splice($tokens, -2);
        }
        return match ($tokens) {
            ['SELECT', 'LAST_INSERT_ROWID', '(', ')'] => [SqlDialect::Sqlite->value],
            ['SELECT', 'LAST_INSERT_ID', '(', ')'] => [SqlDialect::MySql->value, SqlDialect::MariaDb->value],
            // DML scans represent a quoted literal as ?. The mapper parser rejects driver markers.
            ['SELECT', 'LASTVAL', '(', ')'], ['SELECT', 'CURRVAL', '(', '?', ')'] => [SqlDialect::PgSql->value],
            default => self::arithmetic($tokens) ? [] : null,
        };
    }

    /** @param list<string> $tokens */
    private static function arithmetic(array $tokens): bool
    {
        if (array_shift($tokens) !== 'SELECT') {
            return false;
        }
        $operand = true;
        foreach ($tokens as $token) {
            if (ctype_digit($token) || $token === '?' || str_starts_with($token, ':')) {
                $operand = false;
            } elseif (!$operand && in_array($token, ['+', '-', '*', '/', '%'], true)) {
                $operand = true;
            } else {
                return false;
            }
        }
        return !$operand;
    }

    /** @param list<string> $tokens */
    private static function table(array $tokens): string
    {
        if (($tokens[0] ?? '') !== 'SELECT') {
            throw new \RuntimeException('Expected a single SELECT');
        }
        $i = ($tokens[1] ?? '') === 'DISTINCT' ? 2 : 1;
        $aggregate = ($tokens[$i + 1] ?? '') === '(' ? $tokens[$i] : null;
        if ($aggregate !== null) {
            if (!in_array($aggregate, ['MIN', 'MAX', 'COUNT'], true)) {
                throw new \RuntimeException("Unsupported key function or arguments for '{$aggregate}'");
            }
            $i += 2;
        }
        $qualifier = null;
        if ($aggregate === 'COUNT' && ($tokens[$i] ?? '') === '*') {
            ++$i;
        } else {
            [$qualifier] = self::name($tokens, $i);
        }
        if ($aggregate !== null && ($tokens[$i++] ?? '') !== ')') {
            throw new \RuntimeException('Expected one column in the aggregate');
        }
        if (($tokens[$i] ?? '') === 'AS' && SqlLexer::identifier($tokens[$i + 1] ?? '') !== null) {
            $i += 2;
        }
        if (($tokens[$i++] ?? '') !== 'FROM') {
            throw new \RuntimeException('Expected a column FROM one table or a supported connection function');
        }
        [, $source] = self::name($tokens, $i);
        $alias = ($tokens[$i] ?? '') === 'AS';
        if ($alias) {
            ++$i;
        }
        $clauses = ['WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'OFFSET', 'FETCH'];
        if ($alias || (isset($tokens[$i]) && !in_array($tokens[$i], $clauses, true))) {
            $source = SqlLexer::identifier($tokens[$i++] ?? '')
                ?? throw new \RuntimeException('Expected a table alias');
        }
        if (isset($tokens[$i]) && !in_array($tokens[$i], $clauses, true)) {
            throw new \RuntimeException('Expected one table without joins or derived sources');
        }
        if ($qualifier !== null) {
            self::qualifier($qualifier, $source);
        }
        self::checkExpressions($tokens, $i, $source);
        return $source;
    }

    private static function qualifier(string $name, string $source): void
    {
        if ($source !== $name) {
            throw new \RuntimeException("Qualifier '{$name}' does not refer to the key source '{$source}'");
        }
    }

    /** @param list<string> $tokens */
    private static function checkExpressions(array $tokens, int $i, string $source): void
    {
        for ($n = count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];
            if ($token === '.' && ($name = SqlLexer::identifier($tokens[$i - 1] ?? '')) !== null) {
                self::qualifier($name, $source);
            }
            if (isset(SqlKeywords::STATEMENTS[$token]) || isset(SqlKeywords::SET_OPERATORS[$token])
                || in_array($token, ['WITH', 'FROM', 'JOIN', 'INTO', 'TABLE', 'VALUES', SqlLexer::AMBIGUOUS], true)
                // SQLite also allows "x IN table" without a SELECT keyword.
                || ($token === 'IN' && ($tokens[$i + 1] ?? '') !== '(')
            ) {
                throw new \RuntimeException("Cannot scope an additional source at {$token}");
            }
            if ($token === '(' && $i > 0 && !in_array($tokens[$i - 1], [
                'WHERE', 'HAVING', 'BY', 'AND', 'OR', 'XOR', 'NOT', 'IN', '(', ',', '=', '<', '>', '+', '-', '*', '/',
            ], true)) {
                throw new \RuntimeException('Cannot determine the source of a function call');
            }
        }
    }

    /**
     * @param list<string> $tokens
     * @return array{?string, string} Optional qualifier and the column or table name.
     */
    private static function name(array $tokens, int &$i): array
    {
        $name = SqlLexer::identifier($tokens[$i++] ?? '')
            ?? throw new \RuntimeException('Expected a simple column or table name');
        if (($tokens[$i] ?? '') !== '.') {
            return [null, $name];
        }
        ++$i;
        $member = SqlLexer::identifier($tokens[$i++] ?? '')
            ?? throw new \RuntimeException('Expected a qualified column or table name');
        return [$name, $member];
    }
}
