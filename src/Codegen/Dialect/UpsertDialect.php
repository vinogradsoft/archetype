<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

/** @internal Selected by the statement directive, independently of the connection provider. */
abstract readonly class UpsertDialect
{
    /** @param 'pg'|'mysql' $name */
    protected function __construct(
        public string $name,
        public bool $supportsReturning,
    ) {}

    /**
     * @param non-empty-list<string> $conflict
     * @param list<string> $updates
     */
    abstract public function clause(array $conflict, array $updates): string;
}
