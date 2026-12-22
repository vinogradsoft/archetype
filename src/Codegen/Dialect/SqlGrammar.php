<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlScan;

/** @internal Compilation rules. The provider only needs the dialect and its live capabilities. */
final readonly class SqlGrammar
{
    private function __construct(
        public SqlDialect $dialect,
        public UpsertDialect $upsert,
        private string $shareLock = 'FOR SHARE',
        private bool $locks = true,
        private bool $returning = true,
    ) {}

    public static function forDialect(SqlDialect $dialect): self
    {
        static $postgres = new PostgresUpsert();
        static $mysql = new MySqlUpsert();
        static $grammars = [];
        return $grammars[$dialect->value] ??= match ($dialect) {
            SqlDialect::PgSql => new self($dialect, $postgres),
            SqlDialect::MySql => new self($dialect, $mysql, returning: false),
            SqlDialect::MariaDb => new self($dialect, $mysql, shareLock: 'LOCK IN SHARE MODE'),
            SqlDialect::Sqlite => new self($dialect, $postgres, locks: false),
        };
    }

    public function assertUpsert(string $name): void
    {
        if ($name !== $this->upsert->name) {
            throw new \RuntimeException("Dialect '{$this->dialect->value}' requires upsert=\"{$this->upsert->name}\", got \"{$name}\"");
        }
    }

    public function assertCompatible(StatementIr $statement, ?string $staticSql): void
    {
        $name = $this->dialect->value;
        $mode = $this->dialect->lexerMode();
        if (!$this->locks && ($statement->select?->lockMode !== null
            || ($staticSql !== null && SqlClauses::hasTopLevelRowLock($staticSql, $mode)))
        ) {
            throw new \RuntimeException("Dialect '{$name}' does not support row locks");
        }
        if (!$this->returning && $statement->kind !== StatementIr::KIND_SELECT
            && ($statement->insert?->returning !== null
                || ($staticSql !== null && SqlClauses::hasTopLevelReturning($staticSql, $mode)))
        ) {
            throw new \RuntimeException("Dialect '{$name}' does not support RETURNING");
        }
    }

    public static function specializeSql(string $sql, SqlDialect $dialect): string
    {
        if (!str_contains($sql, '--') && !str_contains($sql, '#') && !str_contains($sql, '$')) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Spans, $dialect->lexerMode()) as $offset => $span) {
            if ($offset > $start) {
                $out .= self::bindCode(substr($sql, $start, $offset - $start));
            }
            $out .= match ($span[0]) {
                '-', '#' => ' ',
                '$' => $dialect === SqlDialect::PgSql ? self::dollarLiteral($span) : $span,
                default => $span,
            };
            $start = $offset + strlen($span);
        }
        return $out . self::bindCode(substr($sql, $start));
    }

    private static function bindCode(string $code): string
    {
        if (!str_contains($code, '#{')) {
            return $code;
        }
        return preg_replace('/#\{(' . SqlLexer::PLACEHOLDER_NAME . ')\}/', ':$1', $code)
            ?? throw new \RuntimeException('Cannot specialize SQL placeholders: ' . preg_last_error_msg());
    }

    /**
     * PDO_PGSQL can skip the closing dollar tag after comment syntax or a
     * nested tag, losing every subsequent bind. Keep the bytes in an escape
     * string in those cases. Only rewrite complete tokens from the SQL lexer.
     */
    private static function dollarLiteral(string $span): string
    {
        $end = strpos($span, '$', 1);
        if ($end === false) {
            return $span;
        }
        $size = $end + 1;
        if (strlen($span) < 2 * $size || !str_ends_with($span, substr($span, 0, $size))) {
            return $span;
        }
        $body = substr($span, $size, -$size);
        if (!str_contains($body, '--') && !str_contains($body, '/*') && !str_contains($body, '$')) {
            return $span;
        }
        return "E'" . strtr($body, ["\\" => "\\\\", "'" => "''"]) . "'";
    }

    public function lockClause(StatementIr $statement): ?string
    {
        $mode = $statement->select?->lockMode;
        if ($mode === null) {
            return null;
        }
        $suffix = match ($statement->select->lockWait) {
            null => '',
            SelectOptionsIr::LOCK_WAIT_NOWAIT => ' NOWAIT',
            SelectOptionsIr::LOCK_WAIT_SKIP_LOCKED => ' SKIP LOCKED',
        };
        return match ($mode) {
            SelectOptionsIr::LOCK_UPDATE => 'FOR UPDATE' . $suffix,
            SelectOptionsIr::LOCK_SHARE => $this->shareLock . $suffix,
        };
    }
}
