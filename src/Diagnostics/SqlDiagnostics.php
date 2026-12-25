<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Runtime\SqlExecution;
use Archetype\Database\ClientRegistryInterface;
use Archetype\Database\PdoClient;

final class SqlDiagnostics
{
    /**
     * @param array<CompiledMapping> $mappers
     * @return array{errors: list<string>, warnings: list<string>, stopped?: bool}
     */
    public static function validate(array $mappers, ClientRegistryInterface $registry, bool $strict = false): array
    {
        $errors = [];
        $warnings = [];

        foreach ($mappers as $input) {
            $mapper = $input->mapper;
            $target = $input->dialect;
            foreach ($input->statements as $statement) {
                $label = "[{$mapper->getNamespace()}] {$statement->kind} {$statement->id}: ";
                try {
                    $plan = $statement->sql;
                    $skip = StatementSql::runtimeShape($statement);
                    if ($skip !== null) {
                        $warnings[] = $label . $skip . ' skipped';
                        if ($plan->selectKey === null && $target === null) {
                            continue;
                        }
                    }
                    $name = $statement->client;
                    if (!$registry->has($name)) {
                        $warnings[] = $label . "client '{$name}' not registered";
                        continue;
                    }
                    $client = $registry->get($name);
                    if (!$client instanceof PdoClient) {
                        $warnings[] = $label . "client '{$name}' is not PDO; skipped";
                        continue;
                    }
                    $dialect = StatementSql::clientDialect($client, $name, $target);
                    $allowed = $statement instanceof CompiledDml ? ($statement->insert->selectKey->dialects ?? []) : [];
                    if ($target === null && $allowed !== []) {
                        SqlExecution::assertSelectKeyDialect($client, $allowed, "insert {$statement->id}");
                    }
                } catch (\Throwable $error) {
                    $errors[] = $label . $error->getMessage();
                    if ($strict) {
                        return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                    }
                    continue;
                }

                foreach (['' => $skip === null ? $plan : null, 'selectKey: ' => $plan->selectKey] as $part => $query) {
                    if ($query === null) {
                        continue;
                    }
                    try {
                        $sql = StatementSql::staticSql($query, $statement->id, $dialect);
                        if ($sql === null) {
                            $warnings[] = $label . $part . 'text substitution skipped';
                            continue;
                        }
                        $client->validateSql($sql);
                    } catch (\Throwable $error) {
                        $errors[] = $label . $part . $error->getMessage();
                        if ($strict) {
                            return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                        }
                    }
                }
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }
}
