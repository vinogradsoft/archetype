<?php
declare(strict_types=1);

namespace Archetype\Database;

/** SQL syntax understood by a provider. Server feature checks remain connection-specific. */
enum SqlDialect: string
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

    /** @return 'standard'|'mysql'|'sqlite' */
    public function lexerMode(): string
    {
        return match ($this) {
            self::PgSql => 'standard',
            self::MySql, self::MariaDb => 'mysql',
            self::Sqlite => 'sqlite',
        };
    }
}
