<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Database\ClientRegistryInterface;
use Archetype\Database\PdoClient;
use Archetype\Schema\SchemaMetadata;
use Archetype\Sql\SqlDml;
use Archetype\Sql\SqlIdentifiers;

/**
 * A source identifies the client, schema, table and driver.
 * @phpstan-type Source array{int, string, string, string}
 */
final class SchemaDiagnostics
{
    /**
     * @param CompiledMapping[] $mappers
     * @return array{errors: list<string>, warnings: list<string>, stopped?: bool}
     */
    public static function validate(array $mappers, ClientRegistryInterface $registry, bool $strict = false): array
    {
        $errors = $warnings = [];
        $cache = $defaultSchema = [];

        foreach ($mappers as $mapping) {
            $mapper = $mapping->mapper;
            $namespace = $mapper->getNamespace();
            $tables = [];
            foreach ($mapping->statements as $statement) {
                $label = "[{$namespace}] {$statement->kind} {$statement->id}: ";
                $runtime = StatementSql::runtimeShape($statement);
                if ($runtime !== null) {
                    $warnings[] = $label . $runtime . ' skipped (schema check)';
                    continue;
                }
                $name = $statement->client;
                if (!$registry->has($name)) {
                    $warnings[] = $label . "client '{$name}' not registered";
                    continue;
                }

                $subject = null;
                try {
                    $client = $registry->get($name);
                    if (!$client instanceof PdoClient) {
                        $warnings[] = $label . "client '{$name}' is not PDO; skipped";
                        continue;
                    }
                    $dialect = StatementSql::clientDialect($client, $name, $mapping->dialect);
                    $sql = StatementSql::staticSql($statement->sql, $statement->id, $dialect);
                    if ($sql === null) {
                        $warnings[] = $label . 'text substitution skipped (schema check)';
                        continue;
                    }
                    $write = SqlDml::parse($sql, $dialect?->lexerMode() ?? 'portable');
                    if ($write === null || $write->columns === null) {
                        $warnings[] = $label . 'schema check skipped (unsupported SQL)';
                        continue;
                    }
                    $driver = $client->driverName();
                    if ($driver !== 'pgsql' && $driver !== 'mysql') {
                        $warnings[] = $label . 'schema check skipped (unsupported driver)';
                        continue;
                    }
                    $id = spl_object_id($client);
                    $subject = 'current schema';
                    $schema = $write->schema === null
                        ? ($defaultSchema[$id] ??= SchemaMetadata::currentSchema($client, $driver))
                        : self::sqlName($driver, $write->schema);
                    $table = self::sqlName($driver, $write->table);
                    $subject = "{$schema}.{$table}";
                    $columns = $cache[$id][$schema][$table] ??=
                        SchemaMetadata::columnNames($client, $driver, $schema, $table)['columns'] ?? [];
                    $tables[$statement->id] = [$id, $schema, $table, $driver];
                } catch (\Throwable $error) {
                    $errors[] = $label . ($subject === null ? '' : "schema query failed for {$subject}: ") . $error->getMessage();
                    if ($strict) {
                        return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                    }
                    continue;
                }

                if ($columns === []) {
                    $errors[] = $label . "table '{$subject}' not found";
                    if ($strict) {
                        return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                    }
                    continue;
                }
                foreach ($write->columns as $raw => $_) {
                    $key = SchemaMetadata::columnKey($driver, self::sqlName($driver, $raw));
                    if (!isset($columns[$key])) {
                        $errors[] = $label . "unknown column '{$raw}' in {$subject}";
                        if ($strict) {
                            return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                        }
                    }
                }
            }

            foreach ($mapper->getResultMaps() as $resultMap) {
                $source = self::resolveResultMapTable($tables, $resultMap);
                if ($source === null) {
                    continue;
                }
                [$id, $schema, $table, $driver] = $source;
                $columns = $cache[$id][$schema][$table];
                $label = "[{$namespace}] resultMap {$resultMap->getId()}: ";
                if ($columns === []) {
                    $warnings[] = $label . "table '{$schema}.{$table}' not found";
                    continue;
                }
                foreach ($mapping->objects->results[$resultMap->getId()]->columns as $column) {
                    // Result-map columns are row keys, not SQL tokens.
                    if (!isset($columns[SchemaMetadata::columnKey($driver, $column)])) {
                        $warnings[] = $label . "column '{$column}' not found in {$schema}.{$table}";
                    }
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    private static function sqlName(string $driver, string $token): string
    {
        $name = SqlIdentifiers::unquoteName($token);
        return $driver === 'pgsql' && $token === $name ? strtolower($name) : $name;
    }

    /**
     * @param array<string, Source> $sources
     * @return Source|null
     */
    private static function resolveResultMapTable(array $sources, ResultMapIr $resultMap): ?array
    {
        $source = null;
        $ids = array_merge($resultMap->getInsertIds(), $resultMap->getUpdateIds(), $resultMap->getDeleteIds());
        foreach ($ids as $id) {
            if (!isset($sources[$id])) {
                continue;
            }
            if ($source !== null && $source !== $sources[$id]) {
                return null;
            }
            $source = $sources[$id];
        }
        return $source;
    }
}
