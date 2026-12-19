<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

/** @internal */
final readonly class PostgresUpsert extends UpsertDialect
{
    public function __construct()
    {
        parent::__construct('pg', SqlDialect::Standard, supportsReturning: true);
    }

    protected function clause(array $conflict, array $updates): string
    {
        $target = 'ON CONFLICT (' . implode(', ', $conflict) . ')';
        if ($updates === []) {
            return $target . ' DO NOTHING';
        }
        $assignments = array_map(static fn(string $column): string => "{$column} = EXCLUDED.{$column}", $updates);
        return $target . ' DO UPDATE SET ' . implode(', ', $assignments);
    }
}
