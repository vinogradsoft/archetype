<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Runtime\SqlHelper;

/** @internal Selected by the statement directive, independently of the connection provider. */
abstract readonly class UpsertDialect
{
    /**
     * @param 'pg'|'mysql' $name
     * @param 'standard'|'mysql' $comments
     */
    protected function __construct(
        public string $name,
        public string $comments,
        public bool $supportsReturning,
    ) {}

    public static function resolve(string $name): ?self
    {
        return match (strtolower(trim($name))) {
            'pg', 'postgres', 'postgresql' => new PostgresUpsert(),
            'mysql', 'mariadb' => new MySqlUpsert(),
            default => null,
        };
    }

    /**
     * @param non-empty-list<string> $conflict
     * @param list<string> $updates
     */
    final public function apply(string $sql, array $conflict, array $updates): string
    {
        // The dialect is already known. Remove its line comments before checking clause boundaries.
        $sql = SqlHelper::stripLineComments($sql, $this->comments);
        return SqlHelper::appendConflictClause($sql, $this->clause($conflict, $updates));
    }

    /**
     * @param non-empty-list<string> $conflict
     * @param list<string> $updates
     */
    abstract protected function clause(array $conflict, array $updates): string;
}
