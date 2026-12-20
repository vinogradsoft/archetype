<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Generated\ManagedStations\ManagedStationsRegistry;
use Test\Generated\ManagedStations\ManagedStationsRepository;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;
use Test\Support\WeatherStation;

final class CodegenIdentityMapIntegrationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileFile(__DIR__ . '/../fixtures/xml/codegen/codegen-managed-stations.xml');
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    public static function firstRead(): iterable
    {
        foreach (['direct', 'resolve first', 'resolve after reading'] as $order) {
            yield "mapper, {$order}" => [$order, false];
            yield "repository, {$order}" => [$order, true];
        }
    }

    /** @dataProvider firstRead */
    public function testFirstReadIsTrackedRegardlessOfResolutionOrder(string $order, bool $repository): void
    {
        [$db, $clients] = $this->stations();
        $context = new SessionContext();
        $mapper = ManagedStationsRegistry::create($clients, $context);
        $registry = new MapperRegistry([WeatherStation::class => $mapper], $context);
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $queries = $repository ? new ManagedStationsRepository($mapper) : $mapper;
        $calls = [];
        $db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        if ($order === 'resolve first') {
            self::assertSame($mapper, $registry->getMapper(WeatherStation::class));
        }
        $station = $queries->readStation(1);
        self::assertSame(12, $station->temperature);
        if ($order === 'resolve after reading') {
            self::assertSame($mapper, $registry->getMapper(WeatherStation::class));
        }
        $station->temperature = 15;
        $work->flush();
        $work->flush();
        self::assertSame(15, $db->select('SELECT degrees_c FROM stations WHERE id = 1')[0]['degrees_c']);
        self::assertSame($station, $mapper->readStation(1));
        self::assertSame(['select', 'update', 'select'], $calls);
    }

    public function testCollectionAndPrimaryKeyReadShareAnInstanceBeforeTheWriteMapperExists(): void
    {
        [$db, $clients] = $this->stations();
        $context = new SessionContext();
        $reader = ManagedStationsRegistry::create($clients, $context);
        $calls = [];
        $db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        [$station, $other] = $reader->stations();
        $registry = new MapperRegistry([
            WeatherStation::class => static fn(SessionContext $session) => ManagedStationsRegistry::create($clients, $session),
        ], $context);
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $station->temperature = 15;
        $work->flush();
        $writer = $registry->getMapper(WeatherStation::class);
        self::assertNotSame($reader, $writer);
        self::assertSame($station, $writer->readStation(1));
        self::assertSame($other, $writer->readStation(2));
        self::assertSame(15, $context->snapshotMap->get(WeatherStation::class, '1')['temperature']);
        $work->flush();
        self::assertSame(['select', 'update'], $calls);
        self::assertSame([15, 18], array_column($db->select('SELECT degrees_c FROM stations ORDER BY id'), 'degrees_c'));
    }

    public function testClearingOneSessionLeavesTheOtherInstanceAndPendingChangeIntact(): void
    {
        [$db, $clients] = $this->stations();
        $first = new SessionContext();
        $second = new SessionContext();
        $left = ManagedStationsRegistry::create($clients, $first);
        $right = ManagedStationsRegistry::create($clients, $second);
        $tx = $db->getTransactionManager();
        $discard = new UnitOfWork(new MapperRegistry([WeatherStation::class => $left], $first), $tx);
        $keep = new UnitOfWork(new MapperRegistry([WeatherStation::class => $right], $second), $tx);
        $one = $left->readStation(1);
        $two = $right->readStation(1);
        self::assertNotSame($one, $two);
        $one->temperature = 30;
        $discard->persist($one);
        self::assertSame(12, $two->temperature);
        $two->temperature = 15;
        $keep->persist($two);
        $discard->clearManagedState();
        self::assertSame(0, $discard->pendingCount());
        self::assertSame([], $first->identityMap->getAll());
        self::assertNull($first->snapshotMap->get(WeatherStation::class, '1'));
        self::assertSame(1, $keep->pendingCount());
        self::assertSame($two, $right->readStation(1));
        self::assertSame(12, $second->snapshotMap->get(WeatherStation::class, '1')['temperature']);
        $keep->flush();
        $discard->flush();
        $reloaded = $left->readStation(1);
        self::assertNotSame($one, $reloaded);
        self::assertNotSame($two, $reloaded);
        self::assertSame(15, $reloaded->temperature);
    }

    public function testRejectedRegistrationCannotRebindAnAlreadyUsedMapper(): void
    {
        [$db, $clients] = $this->stations();
        $context = new SessionContext();
        $mapper = ManagedStationsRegistry::create($clients, $context);
        $station = $mapper->readStation(1);
        $station->temperature = 15;
        $foreign = new SessionContext();
        try {
            new MapperRegistry([WeatherStation::class => $mapper], $foreign);
            self::fail('The registry accepted a different session.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString($mapper::class, $error->getMessage());
        }
        self::assertSame($context, $mapper->sessionContext());
        self::assertSame([], $foreign->identityMap->getAll());
        self::assertNull($foreign->snapshotMap->get(WeatherStation::class, '1'));
        self::assertSame($station, $mapper->readStation(1));
        self::assertSame(12, $context->snapshotMap->get(WeatherStation::class, '1')['temperature']);
        $registry = new MapperRegistry([WeatherStation::class => $mapper], $context);
        (new UnitOfWork($registry, $db->getTransactionManager()))->flush();
        self::assertSame(15, $db->select('SELECT degrees_c FROM stations WHERE id = 1')[0]['degrees_c']);
    }

    /** @return array{PdoClient, ClientRegistry} */
    private function stations(): array
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE stations (id INTEGER PRIMARY KEY, degrees_c INTEGER NOT NULL)');
        $db->insert('INSERT INTO stations VALUES (1, 12), (2, 18)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return [$db, $clients];
    }

    public function testSelectUsesIdentityMapWhenIdColumnsPresent(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $methodBlock = $this->extractMethodBlock($mapperCode, 'getUser');
        $this->assertStringContainsString('identityStore->get', $methodBlock);
        $this->assertStringContainsString('identityStore->put', $methodBlock);
        $this->assertStringNotContainsString('MapperHelper::buildKey', $methodBlock);
        $this->assertStringContainsString("isset(\$row['id'])", $methodBlock);
        $this->assertStringContainsString('$this->identityStore = $context->identityMap;', $mapperCode);
        $this->assertStringContainsString('$this->snapshotStore = $context->snapshotMap;', $mapperCode);
        $this->assertStringNotContainsString('sessionContext(', $methodBlock);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
