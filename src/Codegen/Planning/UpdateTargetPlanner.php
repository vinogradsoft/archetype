<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Sql\SqlBoundSelect;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlIdentifiers;

/** @internal Authorize physical SET targets before combining the masks of a graph update chain. */
final class UpdateTargetPlanner
{
    /**
     * @param array<string, string> $writable Snapshot keys to property paths for this statement only.
     * @return array<string, array<string, true>> Snapshot keys written by each fields.* guard.
     */
    public static function plan(LinkedMapping $linked, ResultMapIr $map, StatementIr $statement, array $writable): array
    {
        $write = $linked->writeFor($statement->id, $map);
        $context = "update '{$statement->id}' in resultMap '{$map->getId()}'";
        if ($write !== null) {
            $context .= " with writeMap '{$write->map->getId()}'";
        }
        $fields = $linked->analyzer->fieldTargets($statement);
        if ($fields?->analysis === null) {
            $extra = $fields?->extraColumn;
            $reason = $extra === null ? '' : ". Unexpected column '" . SqlIdentifiers::unquoteName($extra) . "' after </set>";
            if ($fields?->unknownField !== null) {
                $reason = " in fields.{$fields->unknownField}";
            }
            throw new StatementPlanException($statement, "Cannot determine SET targets for {$context}{$reason}");
        }

        // Keep excluded paths in the index. A second spelling must not confer write permission.
        $keys = array_flip($writable);
        $columns = $write->properties ?? self::readColumns($linked, $map, $statement, $fields->analysis->table);
        $index = [];
        foreach ($columns as $name => $path) {
            $index[strtolower($name)][$name] = $path === false ? false : ($keys[$path] ?? false);
        }
        $written = [];
        foreach ($fields->guards as $token => $guards) {
            $name = SqlIdentifiers::unquoteName($token);
            $candidates = $index[strtolower($name)] ?? [];
            $key = self::resolve($linked->dialect, $name, $token[0] === '"', $candidates, $write !== null);
            if ($key === false) {
                $branch = 'fields.' . implode(', fields.', array_keys($guards));
                $hint = $write === null ? '. Use a writeMap if the result columns are aliases' : '';
                throw new StatementPlanException(
                    $statement, "SET column '{$name}' in {$branch} is not writable for {$context}{$hint}",
                );
            }
            foreach ($guards as $guard => $_) {
                $written[$guard][$key] = true;
            }
        }
        return $written;
    }

    /**
     * A result column may be an alias. Only use a simple projection of the updated table
     * on the same client. Conflicting projections require an explicit write map.
     * @return array<string, string|false> Physical column to path, or false for conflicting projections.
     */
    private static function readColumns(
        LinkedMapping $linked, ResultMapIr $map, StatementIr $update, ?string $table,
    ): array {
        $result = $linked->resultColumns[$map->getId()];
        $reads = $linked->features->trackedSelectsByMap[$map->getId()] ?? [];
        if ($table === null || $reads === []) {
            return $result->properties;
        }
        $sources = [];
        foreach ($reads as $id) {
            $read = $linked->statements[$id]->statement;
            if ($read->client !== $update->client || $read->isDynamic() || $read->textSubstitution !== null) {
                continue;
            }
            $source = SqlBoundSelect::parse($read->sql, allowOtherFilters: true);
            if ($source === null) {
                continue;
            }
            $sameTable = match ($linked->dialect) {
                SqlDialect::PgSql => strtolower($source->table) === $table,
                SqlDialect::Sqlite => strcasecmp($source->table, $table) === 0,
                default => $source->table === $table,
            };
            if (!$sameTable) {
                continue;
            }
            // SqlBoundSelect accepts only unquoted names. PostgreSQL folds those before returning a row.
            $projection = $source->columns;
            if ($linked->dialect === SqlDialect::PgSql && $projection !== null) {
                $projection = array_change_key_case(array_map(strtolower(...), $projection));
            }
            foreach ($result->byPath as $path => $alias) {
                if ($projection === null || isset($projection[$alias])) {
                    $sources[$path][$projection[$alias] ?? $alias] = true;
                }
            }
        }
        $columns = [];
        foreach ($result->byPath as $path => $alias) {
            $names = $sources[$path] ?? [$alias => true];
            foreach ($names as $name => $_) {
                $columns[$name] = count($names) === 1 && !isset($columns[$name]) ? $path : false;
            }
        }
        return $columns;
    }

    /** @param array<string, string|false> $candidates Exact mapped names sharing an ASCII spelling. */
    private static function resolve(
        ?SqlDialect $dialect, string $name, bool $quoted, array $candidates, bool $explicit,
    ): string|false {
        // Portable SQL may run on a case-insensitive engine as well as PostgreSQL.
        if ($dialect === null && in_array(false, $candidates, true)) {
            return false;
        }
        // A unique result label may differ in case from an unquoted column. An explicit
        // write map names the physical column, including case on PostgreSQL.
        if ($dialect === SqlDialect::PgSql || ($dialect === null && ($explicit || $quoted || count($candidates) > 1))) {
            return $candidates[$quoted ? $name : strtolower($name)] ?? false;
        }
        return count($candidates) === 1 ? reset($candidates) : false;
    }
}
