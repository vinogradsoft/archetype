<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Codegen\Runtime\SqlLexer;

/** @internal SQL syntax shared across providers. Profiles and connection features are independent. */
enum SqlDialect: string
{
    case Standard = 'standard';
    case MySql = 'mysql';
    case MariaDb = 'mariadb';

    /** @return 'standard'|'mysql' */
    public function commentStyle(): string
    {
        return $this === self::Standard ? 'standard' : 'mysql';
    }

    public function specializeSql(string $sql): string
    {
        $sql = SqlHelper::stripLineComments($sql, $this->commentStyle());
        if (!str_contains($sql, '#{')) {
            return $sql;
        }
        // A validated placeholder can still be literal text in the other dialect.
        return SqlHelper::mapSqlCode($sql, static fn(string $code): string =>
            preg_replace('/#\{(' . SqlLexer::PLACEHOLDER_NAME . ')\}/', ':$1', $code)
                ?? throw new \RuntimeException('Cannot specialize SQL placeholders: ' . preg_last_error_msg())
        );
    }

    public function lockClause(StatementIr $statement): ?string
    {
        $mode = $statement->getLockMode();
        if ($mode === null) {
            return null;
        }
        $suffix = match ($statement->getLockWait()) {
            null => '',
            StatementIr::LOCK_WAIT_NOWAIT => ' NOWAIT',
            StatementIr::LOCK_WAIT_SKIP_LOCKED => ' SKIP LOCKED',
        };
        return match ($mode) {
            StatementIr::LOCK_UPDATE => 'FOR UPDATE' . $suffix,
            StatementIr::LOCK_SHARE => ($this === self::MariaDb ? 'LOCK IN SHARE MODE' : 'FOR SHARE') . $suffix,
        };
    }
}
