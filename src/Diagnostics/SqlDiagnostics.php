<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Generator\Planner\SqlPlan;
use Archetype\Codegen\Generator\Planner\SqlPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Database\ClientRegistryInterface;
use Archetype\Database\PdoClient;

final class SqlDiagnostics
{
    /**
     * @param array<MapperIr|CompiledMapping> $mappers
     * @return array{errors: string[], warnings: string[], stopped?: bool}
     */
    public static function validate(array $mappers, ClientRegistryInterface $registry, bool $strict = false): array
    {
        $errors = [];
        $warnings = [];

        foreach ($mappers as $input) {
            $mapper = $input instanceof CompiledMapping ? $input->mapper : $input;
            $target = $input instanceof CompiledMapping ? $input->dialect : null;
            foreach ($mapper->getStatements() as $statement) {
                $label = "[{$mapper->getNamespace()}] {$statement->getKind()} {$statement->getId()}: ";
                try {
                    $plan = $input instanceof CompiledMapping ? $input->sql[$statement->getId()] : SqlPlanner::plan($statement);
                    $skip = self::runtimeShape($statement);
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
                        $sql = self::staticSql($query, $client, $statement);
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

    private static function staticSql(SqlPlan $plan, PdoClient $client, StatementIr $statement): ?string
    {
        $capabilities = $client->providerCapabilities();
        $variant = $plan->forClient($capabilities->usesMySqlComments);
        if ($variant->textParams !== []) {
            return null;
        }
        $sql = $variant->sql;
        foreach ($variant->filters as $filter) {
            $sql = SqlHelper::appendWhereClause($sql, $filter);
        }
        $lock = $capabilities->usesLockInShareMode && $plan->shareMode !== null ? $plan->shareMode : $plan->lock;
        return $lock === null ? $sql : SqlHelper::appendLockClause($sql, $lock, 'select ' . $statement->getId());
    }

    private static function runtimeShape(StatementIr $statement): ?string
    {
        return match (true) {
            $statement->isDynamic() => 'dynamic SQL',
            $statement->getPolicyScopeParam() !== null => 'runtime policy scope',
            $statement->getWithDeletedParam() !== null => 'optional soft-delete filter',
            $statement->getProjectionId() !== null => 'runtime projection',
            $statement->getCriteriaId() !== null => 'runtime criteria',
            $statement->getPaginationId() !== null => 'runtime pagination',
            default => null,
        };
    }
}
