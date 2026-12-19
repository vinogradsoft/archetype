<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Database\ClientRegistryInterface;
use Archetype\Database\PdoClient;

final class SqlDiagnostics
{
    /**
     * @param array<CompiledMapping> $mappers
     * @return array{errors: string[], warnings: string[], stopped?: bool}
     */
    public static function validate(array $mappers, ClientRegistryInterface $registry, bool $strict = false): array
    {
        $errors = [];
        $warnings = [];

        foreach ($mappers as $input) {
            $mapper = $input->mapper;
            $target = $input->dialect;
            foreach ($mapper->getStatements() as $statement) {
                $label = "[{$mapper->getNamespace()}] {$statement->getKind()} {$statement->getId()}: ";
                try {
                    $plan = $input->sql[$statement->getId()];
                    $skip = StatementSql::runtimeShape($statement);
                    if ($skip !== null) {
                        $warnings[] = $label . $skip . ' skipped';
                        if ($plan->selectKey === null && $target === null) {
                            continue;
                        }
                    }
                    $name = $statement->getClient();
                    if (!$registry->has($name)) {
                        $warnings[] = $label . "client '{$name}' not registered";
                        continue;
                    }
                    $client = $registry->get($name);
                    if (!$client instanceof PdoClient) {
                        $warnings[] = $label . "client '{$name}' is not PDO; skipped";
                        continue;
                    }
                    if ($target !== null) {
                        $driver = $client->driverName() ?? 'unknown';
                        $actual = $driver === 'mysql' && $client->providerCapabilities()->usesLockInShareMode
                            ? SqlTarget::MariaDb : SqlTarget::fromName($driver);
                        if ($actual !== $target) {
                            $found = $actual->value ?? $driver;
                            throw new \RuntimeException("Expected dialect '{$target->value}' for client '{$name}', found '{$found}'");
                        }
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
                        $capabilities = $client->providerCapabilities();
                        $sql = StatementSql::staticSql(
                            $query, $statement->getId(), $capabilities->usesMySqlComments, $capabilities->usesLockInShareMode
                        );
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
