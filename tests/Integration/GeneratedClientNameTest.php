<?php
declare(strict_types=1);

namespace Test\Integration\ClientNames;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientFactoryProvider;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\CityLookup\CityLookupRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface Cities
{
    public function city(int $id): array;
}

final class GeneratedClientNameTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\CityLookup" interface="Test\Integration\ClientNames\Cities">
              <select id="city" client="http" resultType="array">
                SELECT id, name FROM cities WHERE id = #{id}
              </select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    /** @requires extension pdo_sqlite */
    public function testOneMappingUsesTheConnectionNameIndependentlyOfTheProviderKey(): void
    {
        $rows = [['id' => 17, 'name' => 'Sample']];
        $db = $this->cities();
        $local = new ClientRegistry();
        $local->register('http', static fn() => $db);
        self::assertSame($rows, CityLookupRegistry::create($local, new SessionContext())->city(17));

        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('select')
            ->with('SELECT id, name FROM cities WHERE id = :id', self::identicalTo(['id' => 17]))
            ->willReturn($rows);
        $calls = [];
        $factory = static function (string $name, array $params) use (&$calls, $client): Client {
            $calls[] = [$name, $params];
            return $client;
        };
        $custom = new ClientRegistry();
        $custom->registerProvider(new ClientFactoryProvider('sample_sql_adapter', $factory));
        $custom->registerUsingProvider('sample_sql_adapter', 'http', ['source' => 'catalog']);
        $mapper = CityLookupRegistry::create($custom, new SessionContext());
        self::assertSame([], $calls);
        self::assertSame($rows, $mapper->city(17));
        self::assertSame($client, $custom->get('http'));
        self::assertSame([['http', ['source' => 'catalog']]], $calls);
    }

    /** @requires extension pdo_sqlite */
    public function testNamedRouterUsesThePrimaryDuringATransactionAndTheReplicaOutsideIt(): void
    {
        $primary = $this->cities();
        $replica = $this->createMock(Client::class);
        $replica->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('replica'));
        $replica->expects(self::exactly(2))->method('select')->willReturn([['id' => 17, 'name' => 'Replica']]);
        $clients = new ClientRegistry();
        $clients->register('primary', static fn() => $primary);
        $clients->register('replica', static fn() => $replica);
        $clients->registerReadWrite('http', 'primary', 'replica');
        $mapper = CityLookupRegistry::create($clients, new SessionContext());

        self::assertSame('Replica', $mapper->city(17)[0]['name']);
        $clients->withTransaction(['http'], static function () use ($primary, $mapper): void {
            self::assertSame(1, $primary->getTransactionManager()->getLevel());
            self::assertSame('Sample', $mapper->city(17)[0]['name']);
        });
        self::assertSame(0, $primary->getTransactionManager()->getLevel());
        self::assertSame('Replica', $mapper->city(17)[0]['name']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Transactions are not supported by replica');
        $clients->withTransaction(['replica'], static fn() => self::fail('Unexpected transaction'));
    }

    public function testMissingNamedConnectionNeverFallsBackToDefault(): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => self::fail('Unexpected default connection'));
        $mapper = CityLookupRegistry::create($clients, new SessionContext());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Client 'http' not found.");
        $mapper->city(17);
    }

    private function cities(): PdoClient
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE cities (id INTEGER PRIMARY KEY, name TEXT)');
        $db->insert("INSERT INTO cities VALUES (17, 'Sample')");
        return $db;
    }
}
