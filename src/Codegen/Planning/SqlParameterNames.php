<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;

/** @internal Assign stable SQL names before specializing the query for a connection. */
final class SqlParameterNames
{
    /**
     * Include implicit policy keys before allocating names for dotted paths.
     * @return list<string>
     */
    public static function sources(StatementIr $statement): array
    {
        $params = $statement->inputs->params;
        $tenant = $statement->tenantParam;
        $audit = $statement->write?->auditActorParam;
        if ($tenant === null && $audit === null) {
            return $params;
        }
        if ($tenant !== null) {
            $params[] = $tenant;
        }
        if ($audit !== null) {
            $params[] = $audit;
        }
        return array_values(array_unique($params));
    }

    public static function root(string $name): string
    {
        $pos = strpos($name, '.');
        if ($pos === false) {
            return $name;
        }
        return substr($name, 0, $pos);
    }

    /**
     * @param string[] $placeholders
     * @return array<string, string>
     */
    public static function allocate(array $placeholders): array
    {
        $map = [];
        // Dynamic SQL owns the double-underscore namespace for loops and embedded queries.
        foreach ($placeholders as $name) {
            if (!str_contains($name, '.') && !str_starts_with($name, '__')) {
                $map[$name] = $name;
            }
        }
        if (count($map) === count($placeholders)) {
            return $map;
        }
        $used = $map;
        foreach ($placeholders as $name) {
            if (isset($map[$name])) {
                continue;
            }
            $base = str_replace('.', '__', $name);
            if (str_starts_with($base, '__')) {
                $base = 'p' . $base;
            }
            $key = SqlParameters::availableParamName($base, $used);
            $map[$name] = $key;
            $used[$key] = $name;
        }

        return $map;
    }

    /**
     * @param string[] $params
     * @param array<string, string> $paramKeyMap
     * @return array<string, string>
     */
    public static function replacements(array $params, array $paramKeyMap): array
    {
        $replacements = [];
        foreach ($params as $param) {
            $key = $paramKeyMap[$param] ?? $param;
            if ($key !== $param) {
                $replacements[$param] = $key;
            }
        }
        return $replacements;
    }

    /** @return array<string, true> */
    public static function paths(string $sql, SqlDialect $dialect): array
    {
        $active = [];
        foreach (SqlLexer::scan($sql, SqlScan::Paths, $dialect->lexerMode()) as $name) {
            $active[$name] = true;
        }
        return $active;
    }

    /**
     * @param string[] $inputs
     * @return string[]
     */
    public static function textInputs(string $sql, array $inputs, SqlDialect $dialect): array
    {
        if ($inputs === []) {
            return [];
        }
        $active = [];
        SqlFragments::mapSqlCode($sql, static function (string $code) use (&$active): string {
            if (preg_match_all('/\$\{(' . SqlLexer::PLACEHOLDER_NAME . ')\}/', $code, $matches) === false) {
                throw new \RuntimeException('Cannot read text placeholders: ' . preg_last_error_msg());
            }
            $active += array_fill_keys($matches[1], true);
            return $code;
        }, $dialect->lexerMode());
        return array_values(array_filter($inputs, static fn(string $name): bool => isset($active[$name])));
    }
}
