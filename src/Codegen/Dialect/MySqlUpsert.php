<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Database\SqlDialect;

/** @internal MySQL and MariaDB use the unique indexes of the target table. */
final readonly class MySqlUpsert extends UpsertDialect
{
    public function __construct()
    {
        parent::__construct('mysql', SqlDialect::MySql, supportsReturning: false);
    }

    protected function clause(array $conflict, array $updates): string
    {
        $assignments = $updates === []
            ? ["{$conflict[0]} = {$conflict[0]}"]
            : array_map(static fn(string $column): string => "{$column} = VALUES({$column})", $updates);
        return 'ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }
}
