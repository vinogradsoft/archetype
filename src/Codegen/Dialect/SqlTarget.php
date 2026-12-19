<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

/** Optional database selected for a whole build. Actual connection capabilities remain runtime checks. */
enum SqlTarget: string
{
    case PgSql = 'pg';
    case MySql = 'mysql';
    case MariaDb = 'mariadb';
    case Sqlite = 'sqlite';

    public static function fromName(string $name): ?self
    {
        return match (strtolower(trim($name))) {
            'pg', 'pgsql', 'postgres', 'postgresql' => self::PgSql,
            'mysql' => self::MySql,
            'mariadb' => self::MariaDb,
            'sqlite' => self::Sqlite,
            default => null,
        };
    }

    /** @internal */
    public function syntax(): SqlDialect
    {
        return match ($this) {
            self::PgSql, self::Sqlite => SqlDialect::Standard,
            self::MySql => SqlDialect::MySql,
            self::MariaDb => SqlDialect::MariaDb,
        };
    }

    /** @internal Check declared directives and recognizable clauses in a static body. */
    public function assertCompatible(StatementIr $statement, ?string $staticSql): void
    {
        $upsert = $statement->getUpsertDialect();
        $expected = match ($this) {
            self::PgSql, self::Sqlite => 'pg',
            self::MySql, self::MariaDb => 'mysql',
        };
        if ($upsert !== null && $upsert !== $expected) {
            throw new \RuntimeException("Dialect '{$this->value}' requires upsert=\"{$expected}\", got \"{$upsert}\"");
        }
        if ($this === self::Sqlite && ($statement->getLockMode() !== null
            || ($staticSql !== null && SqlHelper::hasTopLevelRowLock($staticSql)))
        ) {
            throw new \RuntimeException("Dialect 'sqlite' does not support row locks");
        }
        if ($this === self::MySql && $statement->getKind() !== StatementIr::KIND_SELECT
            && ($statement->getReturning() !== null
                || ($staticSql !== null && SqlHelper::hasTopLevelReturning($staticSql, 'mysql')))
        ) {
            throw new \RuntimeException("Dialect 'mysql' does not support RETURNING");
        }
    }
}
