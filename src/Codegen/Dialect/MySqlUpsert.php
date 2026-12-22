<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

/** @internal MySQL and MariaDB use the unique indexes of the target table. */
final readonly class MySqlUpsert extends UpsertDialect
{
    public function __construct()
    {
        parent::__construct('mysql', supportsReturning: false);
    }

    public function clause(array $conflict, array $updates): string
    {
        $assignments = $updates === []
            ? ["{$conflict[0]} = {$conflict[0]}"]
            : array_map(static fn(string $column): string => "{$column} = VALUES({$column})", $updates);
        return 'ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }
}
