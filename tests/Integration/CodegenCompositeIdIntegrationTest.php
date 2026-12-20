<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Composite\ExampleComposite\ExampleCompositeRegistry;
use Archetype\Codegen\Composite\ExampleComposite\OrderLine;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface CompositeLookupRepository
{
    public function find(string $__readTx, string $__lookupKey): ?OrderLine;
}

final class CodegenCompositeIdIntegrationTest extends TestCase
{
    /** @requires extension pdo_sqlite */
    public function testLookupLocalsDoNotReplaceSqlArgumentsOnCacheMiss(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\Generated\CompositeLookup" classPrefix="CompositeLookup">
              <resultMap id="Line" type="Archetype\Codegen\Composite\ExampleComposite\OrderLine" cacheUsage="nonstrict_read_write">
                <id property="orderId" column="order_id"/>
                <id property="lineId" column="line_id"/>
                <result property="qty" column="qty"/>
              </resultMap>
              <select id="find" resultMap="Line" lookup="primaryKey">
                SELECT order_id, line_id, qty FROM lines WHERE order_id = #{__readTx} AND line_id = #{__lookupKey}
              </select>
            </mapper>
            XML, CompositeLookupRepository::class);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));

        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE lines (order_id TEXT, line_id TEXT, qty INT, PRIMARY KEY(order_id, line_id))');
        $db->insert("INSERT INTO lines VALUES ('a', 'b', 42)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = Generated\CompositeLookup\CompositeLookupRegistry::create(
            $clients, new SessionContext(), new ArrayL2CacheFactory(new RegionsConfiguration()),
        );

        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $first = $mapper->find('a', 'b');
        self::assertSame(42, $first->qty);
        $tx->rollBack();
        $second = $mapper->find('a', 'b');
        self::assertNotSame($first, $second);
        self::assertSame(42, $second->qty);
        self::assertSame($second, $mapper->find('a', 'b'));
    }

    public function testCompositeIdExtractReturnsArray(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-composite-id.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Composite/ExampleComposite/ExampleCompositeMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);

        $code = $files[$mapperPath];

        $this->assertStringContainsString('return [$id0, $id1];', $code);
    }

    /** @requires extension pdo_sqlite */
    public function testObserverCannotSwitchCompositeKeyBoundariesDuringAWrite(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-composite-id.xml')));
        $draft->mapper->setClassPrefix('CompositeGuard');
        $mapping = (new MappingCompiler())->compileDraft($draft);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE order_lines (order_id TEXT, line_id TEXT, qty INT, PRIMARY KEY(order_id, line_id))');
        $db->insert("INSERT INTO order_lines VALUES ('a|b', 'c', 1), ('a', 'b|c', 2)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = \Archetype\Codegen\Composite\ExampleComposite\CompositeGuardRegistry::create($clients, new SessionContext());
        $registry = new MapperRegistry([OrderLine::class => $mapper], $mapper->sessionContext());
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $line = $registry->getMapper(OrderLine::class)->getOrderLine('a|b', 'c');
        $line->qty = 10;
        $db->setLogger(static function () use ($line, $db): void {
            $db->setLogger(null);
            MapperHelper::assignKey($line, 'orderId', 'a');
            MapperHelper::assignKey($line, 'lineId', 'b|c');
        });
        try {
            $work->persistAll([$line]);
            self::fail('The key components changed during the update.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        $read = 'SELECT qty FROM order_lines ORDER BY qty';
        self::assertSame([1, 2], array_column($db->select($read), 'qty'));
        MapperHelper::assignKey($line, 'orderId', 'a|b');
        MapperHelper::assignKey($line, 'lineId', 'c');
        $work->flush();
        self::assertSame([2, 10], array_column($db->select($read), 'qty'));
    }

    /** @requires extension pdo_sqlite */
    public function testCompositeBoundariesSurviveHydrationFlushAndCacheEviction(): void
    {
        $xml = $this->rootPath('tests/fixtures/xml/codegen/codegen-composite-id-cache.xml');
        $mapping = (new MappingCompiler())->compileFile($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));

        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE order_lines (order_id TEXT, line_id TEXT, qty INT, PRIMARY KEY(order_id, line_id))');
        $db->insert("INSERT INTO order_lines VALUES ('a|b', 'c', 1), ('a', 'b|c', 2)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $mapper = ExampleCompositeRegistry::create($clients, new SessionContext(), $cache);
        $registry = new MapperRegistry([OrderLine::class => $mapper], $mapper->sessionContext());
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $registry->getMapper(OrderLine::class);

        $first = $mapper->getOrderLine('a|b', 'c');
        $second = $mapper->getOrderLine('a', 'b|c');
        self::assertSame([1, 2], [$first->qty, $second->qty]);
        $firstId = ['line_id' => 'c', 'order_id' => 'a|b'];
        $secondId = ['order_id' => 'a', 'line_id' => 'b|c'];
        self::assertTrue($mapper->containsEntity(OrderLine::class, $firstId));
        self::assertTrue($mapper->containsEntity(OrderLine::class, $secondId));
        $mapper->evictEntity(OrderLine::class, $firstId);
        self::assertFalse($mapper->containsEntity(OrderLine::class, $firstId));
        self::assertTrue($mapper->containsEntity(OrderLine::class, $secondId));

        $first->qty = 10;
        $second->qty = 20;
        $work->persist($first);
        $work->persist($second);
        self::assertSame(2, $work->pendingCount());
        $work->flush();
        self::assertFalse($mapper->containsEntity(OrderLine::class, $secondId));
        self::assertSame([10, 20], array_column($db->select('SELECT qty FROM order_lines ORDER BY qty'), 'qty'));
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
