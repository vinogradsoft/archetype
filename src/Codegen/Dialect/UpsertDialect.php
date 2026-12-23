<?php
declare(strict_types=1);

namespace Archetype\Codegen\Dialect;

use Archetype\Codegen\Ir\UpsertIr;

/** @internal Selected by the statement directive, independently of the connection provider. */
abstract readonly class UpsertDialect
{
    /** @param 'pg'|'mysql' $name */
    protected function __construct(
        public string $name,
        public bool $supportsReturning,
    ) {}

    abstract public function clause(UpsertIr $upsert): string;
}
