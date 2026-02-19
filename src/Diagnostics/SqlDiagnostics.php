<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

final class SqlDiagnostics
{
    /**
     * @param MapperIr[] $mappers
     * @return array{errors: string[], warnings: string[], stopped?: bool}
     */
    public static function validate(array $mappers, ClientRegistry $registry, bool $strict = false): array
    {
        $errors = [];
        $warnings = [];

        foreach ($mappers as $mapper) {
            foreach ($mapper->getStatements() as $statement) {
                if ($statement->isDynamic()) {
                    $warnings[] = self::label($mapper, $statement, 'dynamic SQL skipped');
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
                try {
                    $client->validateSql($statement->getSql());
                } catch (\Throwable $e) {
                    $errors[] = self::label($mapper, $statement, $e->getMessage());
                    if ($strict) {
                        return ['errors' => $errors, 'warnings' => $warnings, 'stopped' => true];
                    }
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    private static function label(MapperIr $mapper, StatementIr $statement, string $message): string
    {
        $ns = $mapper->getNamespace();
        $id = $statement->getId();
        $kind = $statement->getKind();
        return "[{$ns}] {$kind} {$id}: {$message}";
    }
}
