<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Database\SqlDialect;

/** @internal Selected by the statement directive, independently of the connection provider. */
abstract readonly class UpsertDialect
{
    /** @param 'pg'|'mysql' $name */
    protected function __construct(
        public string $name,
        public SqlDialect $syntax,
        public bool $supportsReturning,
    ) {}

    /**
     * @param non-empty-list<string> $conflict
     * @param list<string> $updates
     */
    final public function apply(string $sql, array $conflict, array $updates): string
    {
        // The dialect is already known. Remove its line comments before checking clause boundaries.
        $sql = SqlGrammar::specializeSql($sql, $this->syntax);
        return SqlClauses::appendConflictClause($sql, $this->clause($conflict, $updates), $this->syntax->lexerMode());
    }

    /**
     * @param non-empty-list<string> $conflict
     * @param list<string> $updates
     */
    abstract protected function clause(array $conflict, array $updates): string;
}
