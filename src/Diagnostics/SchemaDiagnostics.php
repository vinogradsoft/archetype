<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

final class SchemaDiagnostics
{
    /**
     * @param MapperIr[] $mappers
     * @return array{errors: string[], warnings: string[], stopped?: bool}
     */
    public static function validate(array $mappers, ClientRegistry $registry, bool $strict = false): array
    {
        $errors = [];
        $warnings = [];
        $cache = [];
        $defaultSchema = [];

        foreach ($mappers as $mapper) {
            foreach ($mapper->getStatements() as $statement) {
                if ($statement->isDynamic()) {
                    $warnings[] = self::label($mapper, $statement, 'dynamic SQL skipped (schema check)');
                    continue;
                }
                $clientName = $statement->getClient();
                if (!$registry->has($clientName)) {
                    $warnings[] = self::label($mapper, $statement, "client '{$clientName}' not registered");
                    continue;
                }
                $client = $registry->get($clientName);
                if (!$client instanceof PdoClient) {
                    $warnings[] = self::label($mapper, $statement, "client '{$clientName}' is not PDO; skipped");
                    continue;
                }
                $info = self::parseStatement($statement->getSql());
                if ($info === null) {
                    $warnings[] = self::label($mapper, $statement, 'schema check skipped (unsupported SQL)');
                    continue;
                }
                [$schema, $table] = self::splitTable($info['table'], self::getDefaultSchema($client, $defaultSchema));
                if ($schema === null || $table === null) {
                    $warnings[] = self::label($mapper, $statement, 'schema check skipped (table not resolved)');
                    continue;
                }
                $cols = self::getTableColumns($client, $schema, $table, $cache, $errors);
                if ($cols === null) {
                    $errors[] = self::label($mapper, $statement, "table '{$schema}.{$table}' not found");
                    if ($strict) {
                        return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                    }
                    continue;
                }
                foreach ($info['columns'] as $col) {
                    $norm = self::normalizeColumn($col);
                    if ($norm === null) {
                        continue;
                    }
                    if (!isset($cols[$norm])) {
                        $errors[] = self::label($mapper, $statement, "unknown column '{$col}' in {$schema}.{$table}");
                        if ($strict) {
                            return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                        }
                    }
                }
            }

            foreach ($mapper->getResultMaps() as $resultMap) {
                $tableInfo = self::resolveResultMapTable($mapper, $resultMap);
                if ($tableInfo === null) {
                    continue;
                }
                [$clientName, $tableName] = $tableInfo;
                if (!$registry->has($clientName)) {
                    continue;
                }
                $client = $registry->get($clientName);
                if (!$client instanceof PdoClient) {
                    continue;
                }
                [$schema, $table] = self::splitTable($tableName, self::getDefaultSchema($client, $defaultSchema));
                if ($schema === null || $table === null) {
                    continue;
                }
                $cols = self::getTableColumns($client, $schema, $table, $cache, $errors);
                if ($cols === null) {
                    $warnings[] = self::labelMap($mapper, $resultMap, "table '{$schema}.{$table}' not found");
                    continue;
                }
                foreach (self::resultMapColumns($mapper, $resultMap) as $col) {
                    $norm = self::normalizeColumn($col);
                    if ($norm === null) {
                        continue;
                    }
                    if (!isset($cols[$norm])) {
                        $warnings[] = self::labelMap(
                            $mapper,
                            $resultMap,
                            "column '{$col}' not found in {$schema}.{$table}"
                        );
                    }
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @return array{table:string,columns:string[]}|null
     */
    private static function parseStatement(string $sql): ?array
    {
        $normalized = SqlHelper::normalizeSql($sql);
        if ($normalized === '') {
            return null;
        }
        $lower = strtolower($normalized);
        if (str_starts_with($lower, 'insert')) {
            if (preg_match('/^insert\s+into\s+([^\s(]+)\s*(\(([^)]*)\))?/i', $normalized, $m) !== 1) {
                return null;
            }
            $table = $m[1];
            $columns = [];
            if (isset($m[3]) && $m[3] !== '') {
                foreach (explode(',', $m[3]) as $col) {
                    $col = trim($col);
                    if ($col === '') {
                        continue;
                    }
                    $columns[] = $col;
                }
            }
            return ['table' => $table, 'columns' => $columns];
        }
        if (str_starts_with($lower, 'update')) {
            if (preg_match('/^update\s+([^\s]+)\s+set\s+(.+?)(\s+where|\s+returning|\s*$)/is', $normalized, $m) !== 1) {
                return null;
            }
            $table = $m[1];
            $set = $m[2];
            $columns = [];
            if (preg_match_all('/([a-zA-Z0-9_"`\.]+)\s*=/i', $set, $matches) > 0) {
                foreach ($matches[1] as $col) {
                    $columns[] = $col;
                }
            }
            return ['table' => $table, 'columns' => $columns];
        }
        if (str_starts_with($lower, 'delete')) {
            if (preg_match('/^delete\s+from\s+([^\s;]+)/i', $normalized, $m) !== 1) {
                return null;
            }
            return ['table' => $m[1], 'columns' => []];
        }
        return null;
    }

    /**
     * @return array{0:?string,1:?string}
     */
    private static function splitTable(string $raw, ?string $defaultSchema): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [null, null];
        }
        $raw = rtrim($raw, ';');
        $parts = array_map('trim', explode('.', $raw));
        $parts = array_map(static fn(string $p): string => self::stripQuotes($p), $parts);
        if (count($parts) >= 2) {
            $table = array_pop($parts);
            $schema = implode('.', $parts);
            return [$schema !== '' ? $schema : $defaultSchema, $table];
        }
        return [$defaultSchema, $parts[0] ?? null];
    }

    private static function stripQuotes(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return $value;
        }
        if (($value[0] === '"' && str_ends_with($value, '"'))
            || ($value[0] === '`' && str_ends_with($value, '`'))
        ) {
            return substr($value, 1, -1);
        }
        return $value;
    }

    private static function normalizeColumn(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $parts = explode('.', $value);
        $value = trim(end($parts));
        $value = self::stripQuotes($value);
        if ($value === '') {
            return null;
        }
        return strtolower($value);
    }

    private static function getDefaultSchema(PdoClient $client, array &$cache): ?string
    {
        $key = spl_object_id($client);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $driver = $client->driverName();
        $schema = null;
        try {
            if ($driver === 'pgsql') {
                $row = $client->select('select current_schema() as schema')[0] ?? null;
                $schema = is_array($row) ? (string)($row['schema'] ?? '') : '';
            } elseif ($driver === 'mysql') {
                $row = $client->select('select database() as schema')[0] ?? null;
                $schema = is_array($row) ? (string)($row['schema'] ?? '') : '';
            }
        } catch (\Throwable) {
            $schema = '';
        }
        $schema = $schema !== '' ? $schema : null;
        $cache[$key] = $schema;
        return $schema;
    }

    /**
     * @return array<string,true>|null
     */
    private static function getTableColumns(
        PdoClient $client,
        string $schema,
        string $table,
        array &$cache,
        array &$errors
    ): ?array {
        $key = spl_object_id($client) . ':' . strtolower($schema) . ':' . strtolower($table);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        try {
            $rows = $client->select(
                'select column_name from information_schema.columns where table_schema = :schema and table_name = :table',
                ['schema' => $schema, 'table' => $table]
            );
        } catch (\Throwable $e) {
            $errors[] = "schema query failed for {$schema}.{$table}: {$e->getMessage()}";
            $cache[$key] = null;
            return null;
        }
        if ($rows === []) {
            $cache[$key] = null;
            return null;
        }
        $cols = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['column_name'])) {
                continue;
            }
            $cols[strtolower((string)$row['column_name'])] = true;
        }
        $cache[$key] = $cols;
        return $cols;
    }

    /**
     * @return string[]
     */
    private static function resultMapColumns(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $columns = [];
        foreach ($resultMap->getFields() as $field) {
            $columns[] = $field->getColumn();
        }
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if (!$map instanceof EmbeddableMapIr) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($map->getFields() as $field) {
                $columns[] = $prefix . $field->getColumn();
            }
        }
        $disc = $resultMap->getDiscriminatorColumn();
        if ($disc !== null) {
            $columns[] = $disc;
        }
        return $columns;
    }

    /**
     * @return array{0:string,1:string}|null
     */
    private static function resolveResultMapTable(MapperIr $mapper, ResultMapIr $resultMap): ?array
    {
        $tables = [];
        $clientName = null;
        $ids = array_merge($resultMap->getInsertIds(), $resultMap->getUpdateIds(), $resultMap->getDeleteIds());
        foreach ($ids as $id) {
            $statement = $mapper->getStatement($id);
            if ($statement === null || $statement->isDynamic()) {
                continue;
            }
            $info = self::parseStatement($statement->getSql());
            if ($info === null) {
                continue;
            }
            $client = $statement->getClient();
            if ($clientName === null) {
                $clientName = $client;
            } elseif ($clientName !== $client) {
                return null;
            }
            $tables[strtolower($info['table'])] = $info['table'];
        }
        if (count($tables) !== 1 || $clientName === null) {
            return null;
        }
        return [$clientName, array_values($tables)[0]];
    }

    private static function label(MapperIr $mapper, StatementIr $statement, string $message): string
    {
        $ns = $mapper->getNamespace();
        $id = $statement->getId();
        $kind = $statement->getKind();
        return "[{$ns}] {$kind} {$id}: {$message}";
    }

    private static function labelMap(MapperIr $mapper, ResultMapIr $resultMap, string $message): string
    {
        $ns = $mapper->getNamespace();
        $id = $resultMap->getId();
        return "[{$ns}] resultMap {$id}: {$message}";
    }
}
