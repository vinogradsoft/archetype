<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Database\Client;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;

final class SqlHelperProviderCapabilitiesTest extends TestCase
{
    public function testAssertClientFeatureIsNoopForLegacyClient(): void
    {
        SqlHelper::assertClientFeature(
            new LegacyClient(),
            ProviderCapabilities::FEATURE_LOCKS,
            'select listUsers'
        );

        self::assertTrue(true);
    }

    public function testAssertClientFeatureThrowsForUnsupportedCapability(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("feature 'locks'");

        SqlHelper::assertClientFeature(
            new CapabilityClient(new ProviderCapabilities(
                transactions: true,
                locks: false,
                upsert: true,
                returning: true,
                stream: true,
                bulk: true,
                lastInsertId: true,
            )),
            ProviderCapabilities::FEATURE_LOCKS,
            'select lockUsers'
        );
    }
}

class LegacyClient implements Client
{
    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        return [];
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null, bool $firstColumn = false): iterable
    {
        return [];
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        return [];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        return [];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return [];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return new NoopTransactionExecutor('legacy');
    }
}

final class CapabilityClient extends LegacyClient implements ProviderCapabilitiesProvider
{
    public function __construct(private readonly ProviderCapabilities $capabilities)
    {
    }

    #[\Override]
    public function providerCapabilities(): ProviderCapabilities
    {
        return $this->capabilities;
    }
}
