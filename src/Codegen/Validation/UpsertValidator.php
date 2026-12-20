<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Dialect\UpsertDialectResolver;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlLexicalRules;

/** @internal Check the selected declaration on partial and complete mappings without rewriting its template. */
final class UpsertValidator
{
    public static function validate(StatementIr $statement, ?SqlDialect $target): void
    {
        $insert = $statement->insert;
        if ($insert?->upsertDialect === null) {
            return;
        }
        $name = $insert->upsertDialect;
        $upsert = UpsertDialectResolver::resolve($name);
        if ($upsert === null || $upsert->name !== $name) {
            throw new MappingException("Unsupported upsert dialect '{$name}'");
        }
        if ($insert->returning !== null && !$upsert->supportsReturning) {
            throw new MappingException('returning with upsert is supported only for upsert="pg"');
        }
        try {
            if ($target !== null) {
                SqlGrammar::forDialect($target)->assertUpsert($name);
            }
            $modes = UpsertDialectResolver::lexerModes($name, $target);
            foreach (SqlLexicalRules::distinctModes($statement->sql, $modes) as $mode) {
                $returning = SqlClauses::conflictInsertionPoint($statement->sql, $mode);
                if ($insert->returning !== null && $returning !== null) {
                    throw new \RuntimeException('returning attribute is not allowed when SQL already contains RETURNING');
                }
            }
        } catch (\RuntimeException $error) {
            throw new MappingException($error->getMessage() . " in '{$statement->id}'", previous: $error);
        }
    }
}
