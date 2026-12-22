<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Sql\SqlDialect;

/** @internal Resolve the conflict syntax independently of the target database. */
final class UpsertDialectResolver
{
    public static function resolve(string $name): ?UpsertDialect
    {
        return match (strtolower(trim($name))) {
            'pg', 'postgres', 'postgresql' => SqlGrammar::forDialect(SqlDialect::PgSql)->upsert,
            'mysql', 'mariadb' => SqlGrammar::forDialect(SqlDialect::MySql)->upsert,
            default => null,
        };
    }

    /**
     * The parser also reads inactive profiles. Only the selected statement
     * must be compatible with the build target.
     * @return non-empty-list<'standard'|'mysql'|'sqlite'>
     */
    public static function lexerModes(string $upsert, ?SqlDialect $target): array
    {
        if ($target !== null && SqlGrammar::forDialect($target)->upsert->name === $upsert) {
            return [$target->lexerMode()];
        }
        $modes = [];
        foreach (SqlDialect::cases() as $dialect) {
            if (SqlGrammar::forDialect($dialect)->upsert->name === $upsert) {
                $modes[$dialect->lexerMode()] = true;
            }
        }
        if ($modes === []) {
            throw new \LogicException("No SQL dialect supports upsert '{$upsert}'");
        }
        return array_keys($modes);
    }
}
