<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

use Archetype\Database\Client;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\TransactionScope;
use Archetype\Sql\SqlClauses;

final class SqlExecution
{
    /** @param list<string> $dialects */
    public static function assertSelectKeyDialect(Client $client, array $dialects, string $context): void
    {
        $dialect = $client instanceof ProviderCapabilitiesProvider ? $client->providerCapabilities()->dialect : null;
        if ($dialect === null || !in_array($dialect->value, $dialects, true)) {
            $actual = $dialect->value ?? 'unknown';
            throw new \RuntimeException(
                "selectKey for {$context} requires " . implode(' or ', $dialects) . " connection syntax, got '{$actual}'."
            );
        }
    }

    /**
     * Runtime capability guard. No-op for legacy/custom clients that do not expose capabilities.
     */
    public static function assertClientFeature(
        Client $client,
        string $feature,
        string $context = ''
    ): void {
        if (!$client instanceof ProviderCapabilitiesProvider) {
            return;
        }
        $client->providerCapabilities()->assertFeature($feature, $context !== '' ? $context : null);
    }

    /**
     * @internal All lock clauses are compiled from the validated mapping.
     * @param array<string, string> $overrides
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function appendLock(
        Client $client,
        TransactionScope $scope,
        string $sql,
        string $context,
        string $lock,
        array $overrides = [],
        string $dialect = 'portable',
    ): string {
        if ($client instanceof ProviderCapabilitiesProvider) {
            $capabilities = $client->providerCapabilities();
            $capabilities->assertFeature(ProviderCapabilities::FEATURE_LOCKS, $context);
            $capabilities->assertFeature(ProviderCapabilities::FEATURE_TRANSACTIONS, $context);
            if ($overrides !== [] && $capabilities->dialect !== null) {
                $lock = $overrides[$capabilities->dialect->value] ?? $lock;
            }
        }
        $scope->assertLock($context);
        return SqlClauses::appendLockClause($sql, $lock, $context, $dialect);
    }
}
