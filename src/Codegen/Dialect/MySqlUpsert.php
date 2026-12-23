<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Ir\UpsertIr;

/** @internal MySQL and MariaDB use the unique indexes of the target table. */
final readonly class MySqlUpsert extends UpsertDialect
{
    public function __construct()
    {
        parent::__construct('mysql', supportsReturning: false);
    }

    public function clause(UpsertIr $upsert): string
    {
        $first = $upsert->conflictColumns[0];
        $assignments = $upsert->updateColumns === []
            ? ["{$first} = {$first}"]
            : array_map(static fn(string $column): string => "{$column} = VALUES({$column})", $upsert->updateColumns);
        return 'ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }
}
