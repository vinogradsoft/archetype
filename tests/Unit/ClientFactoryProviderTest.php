<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\Client;
use Archetype\Database\ClientFactoryProvider;
use Archetype\Database\ClientRegistrarInterface;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use PHPUnit\Framework\TestCase;

final class ClientFactoryProviderTest extends TestCase
{
    public function testTheRegistryRejectsAnEmptyProviderKeyBeforeCallingTheFactory(): void
    {
        $provider = new ClientFactoryProvider(" \t", static fn() => self::fail('Unexpected creation'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Provider key must not be empty.');
        (new ClientRegistry())->registerProvider($provider);
    }

    public function testARegistrarCanInstallIndependentFactoriesWithoutARegistry(): void
    {
        $registrar = new class implements ClientRegistrarInterface {
            public array $factories = [];

            #[\Override]
            public function register(string $name, callable $factory): void
            {
                $this->factories[$name] = $factory;
            }
        };
        $calls = [];
        $factory = static function (string $name, array $params) use (&$calls): Client {
            $calls[] = $name;
            return $params['client'];
        };
        $provider = new ClientFactoryProvider('custom', $factory);
        $one = $this->createStub(Client::class);
        $two = $this->createStub(Client::class);
        $provider->register($registrar, 'a', ['client' => $one]);
        $provider->register($registrar, 'b', ['client' => $two]);

        self::assertSame([], $calls);
        self::assertSame($two, $registrar->factories['b']());
        self::assertSame($one, $registrar->factories['a']());
        self::assertSame(['b', 'a'], $calls);
    }

    public function testOnlySuccessfulResolutionsAreCached(): void
    {
        $factory = new class {
            public int $calls = 0;

            public function __invoke(string $name, array $params): Client
            {
                if (++$this->calls === 1) {
                    throw new \RuntimeException("Could not create {$name}");
                }
                return $params['client'];
            }
        };
        $registry = new ClientRegistry();
        $registry->registerProvider(new ClientFactoryProvider('custom', $factory));
        $client = $this->createStub(Client::class);
        $registry->registerUsingProvider('custom', 'api', ['client' => $client]);
        self::assertSame(0, $factory->calls);
        try {
            $registry->get('api');
            self::fail('The first attempt must fail');
        } catch (\RuntimeException $failure) {
            self::assertSame('Could not create api', $failure->getMessage());
        }
        self::assertSame($client, $registry->get('api'));
        self::assertSame($client, $registry->get('api'));
        self::assertSame(2, $factory->calls);
    }

    public function testAnOverrideAffectsOnlyFutureRegistrationsInTheSameRegistry(): void
    {
        $other = new ClientRegistry();
        $registry = new ClientRegistry();
        $registry->registerUsingProvider('pdo_pg', 'before', ['logger' => 42]);
        $client = $this->createStub(Client::class);
        $provider = new ClientFactoryProvider(' PDO_PG ', static fn(string $name, array $params) => $client);
        $registry->registerProvider($provider);
        $registry->registerUsingProvider('pdo_pg', 'after', []);
        self::assertSame($client, $registry->get('after'));

        foreach ([$other, new ClientRegistry()] as $independent) {
            $independent->registerUsingProvider('pdo_pg', 'before', ['logger' => 42]);
            $this->assertBuiltInPdoValidation($independent);
        }
        $this->assertBuiltInPdoValidation($registry);

        $owner = \WeakReference::create($registry);
        unset($registry);
        self::assertNull($owner->get());
    }

    private function assertBuiltInPdoValidation(ClientRegistry $registry): void
    {
        try {
            $registry->get('before');
            self::fail('The original PDO factory must still validate the logger');
        } catch (\RuntimeException $error) {
            self::assertSame("Invalid PDO logger for 'before': expected callable.", $error->getMessage());
        }
    }

    public function testReplacementRespectsTransactionsAndInvalidatesDependentClients(): void
    {
        $registry = new ClientRegistry();
        $factory = static fn(string $name, array $params): Client => $params['client'];
        $registry->registerProvider(new ClientFactoryProvider('custom', $factory));
        $client = $this->createStub(Client::class);
        $tx = new NoopTransactionExecutor('primary');
        $client->method('getTransactionManager')->willReturn($tx);
        $registry->registerUsingProvider('custom', 'primary', ['client' => $client]);
        $registry->registerReadWrite('app', 'primary');
        $router = $registry->get('app');
        $replacement = $this->createStub(Client::class);

        $tx->beginTransaction();
        try {
            $registry->registerUsingProvider('custom', 'primary', ['client' => $replacement]);
            self::fail('An active transaction must prevent replacement');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction', $error->getMessage());
            self::assertSame($client, $registry->get('primary'));
            self::assertSame($router, $registry->get('app'));
        } finally {
            $tx->rollBack();
        }

        $registry->registerUsingProvider('custom', 'primary', ['client' => $replacement]);
        self::assertSame($replacement, $registry->get('primary'));
        self::assertNotSame($router, $registry->get('app'));
    }
}
