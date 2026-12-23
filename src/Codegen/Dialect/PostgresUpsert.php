<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Ir\UpsertIr;

/** @internal */
final readonly class PostgresUpsert extends UpsertDialect
{
    public function __construct()
    {
        parent::__construct('pg', supportsReturning: true);
    }

    public function clause(UpsertIr $upsert): string
    {
        $target = 'ON CONFLICT (' . implode(', ', $upsert->conflictColumns) . ')';
        if (!$upsert->writesOnConflict) {
            return $target . ' DO NOTHING';
        }
        $assignments = array_map(static fn(string $column): string => "{$column} = EXCLUDED.{$column}", $upsert->updateColumns);
        return $target . ' DO UPDATE SET ' . implode(', ', $assignments);
    }
}
