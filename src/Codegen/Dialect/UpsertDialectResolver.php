<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Database\SqlDialect;

/** @internal Resolve aliases once per INSERT, before parsing its SQL. */
final class UpsertDialectResolver
{
    public static function resolve(string $name, ?SqlDialect $target = null): ?UpsertDialect
    {
        return match (strtolower(trim($name))) {
            'pg', 'postgres', 'postgresql' => new PostgresUpsert($target === SqlDialect::Sqlite ? $target : SqlDialect::PgSql),
            'mysql', 'mariadb' => new MySqlUpsert(),
            default => null,
        };
    }
}
