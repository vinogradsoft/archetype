<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

/** @internal Resolve aliases once per INSERT, before parsing its SQL. */
final class UpsertDialectResolver
{
    public static function resolve(string $name): ?UpsertDialect
    {
        return match (strtolower(trim($name))) {
            'pg', 'postgres', 'postgresql' => new PostgresUpsert(),
            'mysql', 'mariadb' => new MySqlUpsert(),
            default => null,
        };
    }
}
