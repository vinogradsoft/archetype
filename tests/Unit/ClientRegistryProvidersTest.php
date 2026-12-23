<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\BuiltInClientRegistrarInterface;
use Archetype\Database\Client;
use Archetype\Database\ClientProviderInterface;
use Archetype\Database\ClientRegistrarInterface;
use Archetype\Database\ClientRegistrationInterface;
use Archetype\Database\ClientRegistry;
use Archetype\Database\HttpClientProvider;
use Archetype\Database\HttpTransportInterface;
use Archetype\Database\HttpTransportResponse;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\PdoMyClientProvider;
use Archetype\Database\PdoPgClientProvider;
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

    public static function builtInClients(): iterable
    {
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL' => ['mysql'];
        yield 'split' => ['split'];
        yield 'HTTP' => ['http'];
    }

    /** @dataProvider builtInClients */
    public function testBuiltInFactoriesReleaseTheRegistryAndItsOtherClients(string $kind): void
    {
        $registry = new ClientRegistry();
        $registry->register('primary', static fn() => new DummyClient());
        $primary = \WeakReference::create($registry->get('primary'));
        $owner = \WeakReference::create($registry);
        match ($kind) {
            'pgsql' => $registry->registerPdoPg('connection', []),
            'mysql' => $registry->registerPdoMy('connection', []),
            'split' => $registry->registerReadWrite('connection', 'primary'),
            'http' => $registry->registerHttp('connection', []),
        };
        unset($registry);

        self::assertNull($owner->get());
        self::assertNull($primary->get());
    }

    public function testKeepingAnHttpClientDoesNotRetainOtherConnections(): void
    {
        $registry = new ClientRegistry(dnsResolver: static fn() => ['93.184.216.34']);
        $registry->register('primary', static fn() => new DummyClient());
        $primary = \WeakReference::create($registry->get('primary'));
        $registry->registerHttp('api', ['base_uri' => 'https://example.com']);
        $api = $registry->get('api');
        unset($registry);

        self::assertNull($primary->get());
        self::assertInstanceOf(Client::class, $api);
    }

    public function testCustomFactoryRemainsLazyAndReceivesNoArguments(): void
    {
        $attempts = 0;
        $registry = new ClientRegistry();
        $registry->register('primary', static function (string $name = 'default') use (&$attempts): Client {
            self::assertSame('default', $name);
            $attempts++;
            return new DummyClient();
        });

        self::assertSame(0, $attempts);
        self::assertSame($registry->get('primary'), $registry->get('primary'));
        self::assertSame(1, $attempts);
    }

    public function testNumericClientAndProviderNamesRoundTripAsStrings(): void
    {
        $registry = new ClientRegistry();
        $provider = $this->createStub(ClientProviderInterface::class);
        $provider->method('key')->willReturn('17');
        $registry->registerProvider($provider);
        $registry->register('1', static fn() => new DummyClient());
        $registry->registerReadWrite('2', '1');
        $alias = $registry->get('2');
        self::assertSame(['1', '2'], $registry->names());
        $registry->register('1', static fn() => new DummyClient());
        self::assertNotSame($alias, $registry->get('2'));
        self::assertContains('17', $registry->providerNames());
    }

    public function testChangingTheReplicaCannotLoseARoutersActiveTransaction(): void
    {
        $registry = new ClientRegistry();
        $registry->register('primary', static fn() => new DummyClient());
        $registry->register('replica', static fn() => new DummyClient());
        $registry->registerReadWrite('main', 'primary', 'replica');
        $router = $registry->get('main');
        $replica = $registry->get('replica');
        $tx = $router->getTransactionManager();
        $tx->beginTransaction();
        try {
            $registry->register('replica', static fn() => new DummyClient());
            self::fail('The alias has an active transaction');
        } catch (\LogicException $error) {
            self::assertStringContainsString('main', $error->getMessage());
            self::assertSame($router, $registry->get('main'));
            self::assertSame($replica, $registry->get('replica'));
        } finally {
            $tx->rollBack();
        }
        $registry->register('replica', static fn() => new DummyClient());
        self::assertNotSame($router, $registry->get('main'));
    }

    public function testRegisterUsingUnknownProviderThrows(): void
    {
        $registry = new ClientRegistry();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Client provider 'missing' is not registered.");
        $registry->registerUsingProvider('missing', 'default', []);
    }

    public function testReplacingAnUnderlyingClientRebuildsOnlyDependentClients(): void
    {
        $registry = new ClientRegistry();
        $registry->register('other', static fn() => new DummyClient());
        $registry->register('primary', static fn() => new DummyClient());
        $registry->register('replica', static fn() => new DummyClient());
        $registry->registerReadWrite('app', 'primary', 'replica');
        $registry->register('alias', static fn() => $registry->get('app'));
        $other = $registry->get('other');
        $primary = $registry->get('primary');
        $router = $registry->get('app');
        self::assertSame($router, $registry->get('alias'));

        $registry->register('primary', static fn() => new DummyClient());
        self::assertNotSame($primary, $registry->get('primary'));
        self::assertNotSame($router, $registry->get('alias'));
        $newRouter = $registry->get('app');
        self::assertSame($newRouter, $registry->get('alias'));

        $registry->register('replica', static fn() => new DummyClient());
        self::assertNotSame($newRouter, $registry->get('app'));
        self::assertSame($registry->get('app'), $registry->get('alias'));
        self::assertSame($other, $registry->get('other'));
    }

    public function testReregisteringAnAliasDropsItsOldDependencies(): void
    {
        $registry = new ClientRegistry();
        $registry->register('db', static fn() => new DummyClient());
        $registry->registerReadWrite('app', 'db');
        $registry->get('app');
        $registry->register('app', static fn() => new DummyClient());
        $independent = $registry->get('app');
        $registry->register('db', static fn() => new DummyClient());
        self::assertSame($independent, $registry->get('app'));
    }

    public function testReplacementCannotDetachAnActiveTransaction(): void
    {
        $registry = new ClientRegistry();
        $registry->register('db', static fn() => new DummyClient());
        $registry->registerReadWrite('app', 'db');
        $client = $registry->get('db');
        $router = $registry->get('app');
        $client->getTransactionManager()->beginTransaction();
        try {
            $registry->register('db', static fn() => new DummyClient());
            self::fail('Expected an active transaction to prevent replacement');
        } catch (\LogicException $e) {
            self::assertStringContainsString('transaction', $e->getMessage());
        } finally {
            $client->getTransactionManager()->rollBack();
        }
        self::assertSame($client, $registry->get('db'));
        self::assertSame($router, $registry->get('app'));
    }

    public function testIndirectCycleStopsBeforeReenteringTheFactoryAndCanBeCorrected(): void
    {
        $registry = new ClientRegistry();
        $registry->registerReadWrite('app', 'database');
        $calls = 0;
        $registry->register('database', static function () use ($registry, &$calls): Client {
            if (++$calls > 1) {
                throw new \RuntimeException('Re-entered the database factory');
            }
            return $registry->get('app');
        });
        try {
            $registry->get('app');
            self::fail('Expected the dependency cycle to be detected');
        } catch (\LogicException $error) {
            self::assertStringContainsString('app -> database -> app', $error->getMessage());
        }

        self::assertSame(1, $calls);
        $registry->register('database', static fn() => new DummyClient());
        self::assertSame($registry->get('app'), $registry->get('app'));
    }

    public function testInvalidFactoryResultIsNotRemembered(): void
    {
        $registry = new ClientRegistry();
        $attempts = 0;
        $registry->register('billing', static function () use (&$attempts): object {
            return ++$attempts === 1 ? new \stdClass() : new DummyClient();
        });
        try {
            $registry->get('billing');
            self::fail('Expected an invalid client to be rejected');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('billing', $error->getMessage());
        }
        self::assertInstanceOf(DummyClient::class, $registry->get('billing'));
        self::assertSame(2, $attempts);
    }

    public function testCustomProviderCanRegisterClient(): void
    {
        $registry = new ClientRegistry();
        $registry->registerProvider(new DummyClientProvider());
        $registry->registerUsingProvider('dummy', 'dummy_client', []);

        self::assertTrue($registry->has('dummy_client'));
        self::assertInstanceOf(DummyClient::class, $registry->get('dummy_client'));
    }

    public static function builtInRegistrations(): iterable
    {
        yield 'PostgreSQL' => [new PdoPgClientProvider(), 'pdo_pg', 'registerPdoPg'];
        yield 'MySQL' => [new PdoMyClientProvider(), 'pdo_my', 'registerPdoMy'];
        yield 'HTTP' => [new HttpClientProvider(), 'http', 'registerHttp'];
    }

    /** @dataProvider builtInRegistrations */
    public function testDefaultHandlersAndExplicitProvidersUseTheSameRegistrationMethod(
        PdoPgClientProvider|PdoMyClientProvider|HttpClientProvider $provider,
        string $key,
        string $method
    ): void {
        self::assertSame($key, $provider->key());
        $params = ['value' => 123];
        $registrar = $this->createMock(BuiltInClientRegistrarInterface::class);
        $registrar->expects(self::once())->method($method)->with('analytics', $params);
        $provider->register($registrar, 'analytics', $params);

        $registry = $this->getMockBuilder(ClientRegistry::class)->onlyMethods([$method])->getMock();
        $registry->expects(self::once())->method($method)->with('analytics', $params);
        $registry->registerUsingProvider($key, 'analytics', $params);
    }

    public static function httpRegistrations(): iterable
    {
        yield 'shared default callback' => [null];
        yield 'shared provider instance' => [new HttpClientProvider()];
    }

    /** @dataProvider httpRegistrations */
    public function testSharedProviderUsesTheTransportOfTheReceivingRegistry(?HttpClientProvider $provider): void
    {
        foreach (['one', 'two'] as $name) {
            $transport = $this->createMock(HttpTransportInterface::class);
            $transport->method('supportsIpPinning')->willReturn(true);
            $transport->expects(self::once())->method('postJson')
                ->willReturn(new HttpTransportResponse(200, json_encode(['rows' => [['name' => $name]]], JSON_THROW_ON_ERROR)));
            $registry = new ClientRegistry($transport, static fn() => ['93.184.216.34']);
            if ($provider !== null) {
                $registry->registerProvider($provider);
            }
            $registry->registerUsingProvider('http', 'api', ['base_uri' => 'https://api.example.test']);
            self::assertSame([['name' => $name]], $registry->get('api')->select('SELECT name'));
            $owner = \WeakReference::create($registry);
            unset($registry);
            self::assertNull($owner->get());
        }
    }

    public function testClusterProviderRegistersThePairAndTheRouterThroughTheContract(): void
    {
        $registry = new class extends ClientRegistry {
            public int $registrations = 0;

            #[\Override]
            public function registerProvider(ClientProviderInterface $provider): void
            {
                ++$this->registrations;
                parent::registerProvider($provider);
            }
        };
        $provider = new class implements ClientProviderInterface {
            public \WeakReference $owner;

            #[\Override]
            public function key(): string { return ' Cluster '; }

            #[\Override]
            public function register(ClientRegistrationInterface $registry, string $name, array $params): void
            {
                $this->owner = \WeakReference::create($registry);
                $registry->register($name . '.primary', static fn() => $params['primary']);
                $registry->register($name . '.replica', static fn() => $params['replica']);
                $registry->registerReadWrite($name, $name . '.primary', $name . '.replica');
            }
        };
        $params = ['primary' => new DummyClient(), 'replica' => new DummyClient()];
        $registry->registerProvider(provider: $provider);
        $registry->registerUsingProvider(providerKey: 'CLUSTER', name: 'app', params: $params);

        self::assertSame(1, $registry->registrations);
        self::assertSame($registry, $provider->owner->get());
        self::assertSame(['app', 'app.primary', 'app.replica'], $registry->names());
        self::assertSame($params['replica'], $registry->get('app.replica'));
        self::assertSame($params['primary']->getTransactionManager(), $registry->get('app')->getTransactionManager());
    }

    /** @dataProvider builtInProviderKeys */
    public function testProviderRegistrationIsLazyAndCanBeReplaced(string $key): void
    {
        $registry = new ClientRegistry();
        $registry->registerUsingProvider($key, 'db', ['logger' => 42]);
        self::assertTrue($registry->has('db'));
        try {
            $registry->get('db');
            self::fail('Expected invalid provider settings on first resolution.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("'db'", $error->getMessage());
        }

        $provider = new class($key) implements ClientProviderInterface {
            public int $calls = 0;
            public function __construct(private string $key) {}
            public function key(): string { return ' ' . strtoupper($this->key) . ' '; }
            public function register(ClientRegistrarInterface $registry, string $name, array $params): void
            {
                $this->calls++;
                $registry->register($name, static fn() => $params['instance']);
            }
        };
        $registry->registerProvider($provider);
        $one = new DummyClient();
        $registry->registerUsingProvider($key, 'db', ['instance' => $one]);
        $registry->registerReadWrite('app', 'db');
        $router = $registry->get('app');
        self::assertSame($one, $registry->get('db'));

        $two = new DummyClient();
        $registry->registerUsingProvider($key, 'db', ['instance' => $two]);
        self::assertSame($two, $registry->get('db'));
        self::assertNotSame($router, $registry->get('app'));
        self::assertSame(2, $provider->calls);
    }

    public static function builtInProviderKeys(): iterable
    {
        yield ['pdo_pg'];
        yield ['pdo_my'];
        yield ['http'];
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
    public function register(ClientRegistrarInterface $registry, string $name, array $params): void
    {
        $registry->register($name, static fn (): Client => new DummyClient());
    }
}

final class DummyClient implements Client, ProviderCapabilitiesProvider
{
    private ?TransactionExecutor $tx = null;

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
        return $this->tx ??= new NoopTransactionExecutor('dummy');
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
            bulk: false,
            lastInsertId: false,
        );
    }
}
