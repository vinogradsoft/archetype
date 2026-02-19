<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\Client;
use Archetype\Database\ClientProviderInterface;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;

final class ClientRegistryProvidersTest extends TestCase
{
    public function testDefaultProvidersAreRegistered(): void
    {
        $registry = new ClientRegistry();

        self::assertTrue($registry->hasProvider('pdo_pg'));
        self::assertTrue($registry->hasProvider('pdo_my'));
        self::assertTrue($registry->hasProvider('http'));
    }

    public function testRegisterUsingUnknownProviderThrows(): void
    {
        $registry = new ClientRegistry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Client provider 'missing' is not registered.");
        $registry->registerUsingProvider('missing', 'default', []);
    }

    public function testCustomProviderCanRegisterClient(): void
    {
        $registry = new ClientRegistry();
        $registry->registerProvider(new DummyClientProvider());
        $registry->registerUsingProvider('dummy', 'dummy_client', []);

        self::assertTrue($registry->has('dummy_client'));
        self::assertInstanceOf(DummyClient::class, $registry->get('dummy_client'));
    }

    public function testCustomProviderCanExposeCapabilities(): void
    {
        $registry = new ClientRegistry();
        $registry->registerProvider(new DummyClientProvider());
        $registry->registerUsingProvider('dummy', 'dummy_client', []);

        $client = $registry->get('dummy_client');
        self::assertInstanceOf(ProviderCapabilitiesProvider::class, $client);
        $caps = $client->providerCapabilities();
        self::assertFalse($caps->supports(ProviderCapabilities::FEATURE_TRANSACTIONS));
        self::assertTrue($caps->supports(ProviderCapabilities::FEATURE_STREAM));
    }
}

final class DummyClientProvider implements ClientProviderInterface
{
    #[\Override]
    public function key(): string
    {
        return 'dummy';
    }

    /**
     * @param array<string,mixed> $params
     */
    #[\Override]
    public function register(ClientRegistry $registry, string $name, array $params): void
    {
        $registry->register($name, static fn (): Client => new DummyClient());
    }
}

final class DummyClient implements Client, ProviderCapabilitiesProvider
{
    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        return [];
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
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
        return new NoopTransactionExecutor('dummy');
    }

    #[\Override]
    public function providerCapabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            transactions: false,
            locks: false,
            upsert: false,
            returning: false,
            stream: true,
            bulk: false
        );
    }
}
