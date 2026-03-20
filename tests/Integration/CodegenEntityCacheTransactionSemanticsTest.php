<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\Lock;
use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\TimestampRegion;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\AbstractDbTransactionExecutor;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;

final class CodegenEntityCacheTransactionSemanticsTest extends TestCase
{
    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testReadWriteCacheSyncRunsOnlyAfterCommit(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new EntityCacheTestClient($tx);
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheConcurrentMemoryRegion('users.rw.entity');
        $mapper = $this->createReadWriteMapper($client, $region);

        $entity = new \Archetype\Codegen\User\ExampleCrudRw\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);

        $this->assertSame(0, $region->putCount());
        $this->assertSame(0, $region->evictCount());
        $this->assertNull($region->get('1'));
        $this->assertSame(0, $client->selectCount());

        $this->assertTrue($tx->commit());

        $this->assertSame(1, $client->selectCount());
        $this->assertSame(1, $region->putCount());
        $this->assertSame(0, $region->evictCount());
        $entry = $region->get('1');
        $this->assertIsArray($entry);
        $this->assertSame('db-fresh', $entry['row']['name'] ?? null);
    }

    public function testReadWriteCacheSyncIsDroppedOnRollback(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new EntityCacheTestClient($tx);
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheConcurrentMemoryRegion('users.rw.entity');
        $mapper = $this->createReadWriteMapper($client, $region);

        $entity = new \Archetype\Codegen\User\ExampleCrudRw\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);
        $this->assertTrue($tx->rollBack());

        $this->assertSame(0, $client->selectCount());
        $this->assertSame(0, $region->putCount());
        $this->assertSame(0, $region->evictCount());
        $this->assertNull($region->get('1'));
    }

    public function testNonStrictCacheUsesPostCommitEvict(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new EntityCacheTestClient($tx);

        $region = new EntityCacheConcurrentMemoryRegion('users.entity');
        $region->put('1', ['row' => ['id' => 1, 'name' => 'stale']], 0);
        $initialPutCount = $region->putCount();
        $mapper = $this->createNonStrictMapper($client, $region);

        $entity = new \Archetype\Codegen\User\ExampleCrud\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);

        $this->assertIsArray($region->get('1'));
        $this->assertSame(0, $region->evictCount());
        $this->assertSame(0, $client->selectCount());

        $this->assertTrue($tx->commit());

        $this->assertNull($region->get('1'));
        $this->assertSame(1, $region->evictCount());
        $this->assertSame($initialPutCount, $region->putCount());
        $this->assertSame(0, $client->selectCount());
    }

    public function testReadWriteCacheSyncRunsAfterOuterCommitWithSavepoints(): void
    {
        $tx = new EntityCacheSavepointTx('default');
        $client = new EntityCacheTestClient($tx);
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheConcurrentMemoryRegion('users.rw.entity');
        $mapper = $this->createReadWriteMapper($client, $region);

        $entity = new \Archetype\Codegen\User\ExampleCrudRw\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);

        $this->assertSame(0, $region->putCount());
        $this->assertSame(0, $client->selectCount());

        $this->assertTrue($tx->commit());
        $this->assertSame(0, $region->putCount());
        $this->assertSame(0, $client->selectCount());

        $this->assertTrue($tx->commit());
        $this->assertSame(1, $client->selectCount());
        $this->assertSame(1, $region->putCount());
        $this->assertIsArray($region->get('1'));
    }

    public function testReadWriteCacheSyncIsDiscardedWhenSavepointIsRolledBack(): void
    {
        $tx = new EntityCacheSavepointTx('default');
        $client = new EntityCacheTestClient($tx);
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheConcurrentMemoryRegion('users.rw.entity');
        $mapper = $this->createReadWriteMapper($client, $region);

        $entity = new \Archetype\Codegen\User\ExampleCrudRw\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);
        $this->assertTrue($tx->rollBack());

        $this->assertSame(0, $region->putCount());
        $this->assertSame(0, $client->selectCount());

        $this->assertTrue($tx->commit());
        $this->assertSame(0, $client->selectCount());
        $this->assertSame(0, $region->putCount());
        $this->assertSame(0, $region->evictCount());
        $this->assertNull($region->get('1'));
    }

    private function createReadWriteMapper(EntityCacheTestClient $client, EntityCacheConcurrentMemoryRegion $region): object
    {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        $cacheFactory = new EntityCacheTestFactory(
            new RegionsConfiguration(0),
            $region,
            new EntityCacheMemoryRegion('query.region'),
            new EntityCacheTimestampMemoryRegion('timestamps')
        );

        return \Archetype\Codegen\User\ExampleCrudRw\ExampleCrudRwRegistry::create($registry, $cacheFactory);
    }

    private function createNonStrictMapper(EntityCacheTestClient $client, EntityCacheConcurrentMemoryRegion $region): object
    {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        $cacheFactory = new EntityCacheTestFactory(
            new RegionsConfiguration(0),
            $region,
            new EntityCacheMemoryRegion('query.region'),
            new EntityCacheTimestampMemoryRegion('timestamps')
        );

        return \Archetype\Codegen\User\ExampleCrud\ExampleCrudRegistry::create($registry, $cacheFactory);
    }

    private static function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        foreach ([
            'tests/fixtures/xml/codegen/codegen-user-entity-cache.xml',
            'tests/fixtures/xml/codegen/codegen-user-entity-cache-readwrite.xml',
        ] as $relative) {
            $path = self::rootPath($relative);
            if (!is_file($path)) {
                throw new \RuntimeException("Fixture not found: {$relative}");
            }
            $mapper = $parser->parseFile($path);
            foreach ($generator->write($mapper, $outDir) as $file) {
                $files[$file] = true;
            }
        }

        foreach (array_keys($files) as $file) {
            require_once $file;
        }

        self::$generated = true;
    }

    private static function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

final class EntityCacheTestClient implements Client
{
    /** @var array<string, array<string, mixed>> */
    private array $rowsById = [];
    private int $selectCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function setRow(string $id, array $row): void
    {
        $this->rowsById[$id] = $row;
    }

    public function selectCount(): int
    {
        return $this->selectCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        $this->selectCount++;
        $id = $this->extractFirstScalar($bindValues);
        if ($id === null) {
            return [];
        }
        $row = $this->rowsById[(string)$id] ?? null;
        if (!is_array($row)) {
            return [];
        }
        return [$row];
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        foreach ($this->select($query, $bindValues) as $row) {
            yield $row;
        }
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '1', 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        return ['rowCount' => 1];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return ['rowCount' => 1];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    private function extractFirstScalar(?array $bindValues): int|string|float|bool|null
    {
        if (!is_array($bindValues)) {
            return null;
        }
        foreach ($bindValues as $value) {
            if (is_scalar($value) || $value === null) {
                return $value;
            }
        }
        return null;
    }
}

class EntityCacheMemoryRegion implements Region
{
    /** @var array<string, mixed> */
    protected array $items = [];
    private int $putCount = 0;
    private int $evictCount = 0;
    private int $evictAllCount = 0;

    public function __construct(
        private readonly string $name
    ) {
    }

    public function putCount(): int
    {
        return $this->putCount;
    }

    public function evictCount(): int
    {
        return $this->evictCount;
    }

    public function evictAllCount(): int
    {
        return $this->evictAllCount;
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function get(string $key): mixed
    {
        return $this->items[$key] ?? null;
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $this->putCount++;
        $this->items[$key] = $value;
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->evictCount++;
        unset($this->items[$key]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->evictAllCount++;
        $this->items = [];
    }
}

final class EntityCacheConcurrentMemoryRegion extends EntityCacheMemoryRegion implements ConcurrentRegion
{
    private int $lockCount = 0;
    private int $unlockCount = 0;

    public function lockCount(): int
    {
        return $this->lockCount;
    }

    public function unlockCount(): int
    {
        return $this->unlockCount;
    }

    #[\Override]
    public function lock(string $key): Lock
    {
        $this->lockCount++;
        return new Lock($key . ':' . (string)$this->lockCount, 0);
    }

    #[\Override]
    public function unlock(string $key, Lock $lock): void
    {
        $this->unlockCount++;
    }
}

final class EntityCacheTimestampMemoryRegion extends EntityCacheMemoryRegion implements TimestampRegion
{
    #[\Override]
    public function update(string $key): void
    {
        $this->put($key, time(), 0);
    }

    #[\Override]
    public function getTimestamp(string $key): ?int
    {
        $value = $this->get($key);
        return is_int($value) ? $value : null;
    }
}

final class EntityCacheTestFactory implements L2CacheFactory
{
    public function __construct(
        private readonly RegionsConfiguration $regionsConfiguration,
        private readonly Region $entityRegion,
        private readonly Region $queryRegion,
        private readonly TimestampRegion $timestampRegion
    ) {
    }

    #[\Override]
    public function getRegionsConfiguration(): RegionsConfiguration
    {
        return $this->regionsConfiguration;
    }

    #[\Override]
    public function getEntityRegion(string $regionName): Region
    {
        return $this->entityRegion;
    }

    #[\Override]
    public function getCollectionRegion(string $regionName): Region
    {
        return $this->queryRegion;
    }

    #[\Override]
    public function getQueryRegion(string $regionName): Region
    {
        return $this->queryRegion;
    }

    #[\Override]
    public function getTimestampRegion(string $regionName = 'timestamps'): TimestampRegion
    {
        return $this->timestampRegion;
    }
}

final class EntityCacheSavepointTx extends AbstractDbTransactionExecutor
{
    #[\Override]
    protected function beginTransactionImpl(): bool
    {
        return true;
    }

    #[\Override]
    protected function rollBackImpl(): bool
    {
        return true;
    }

    #[\Override]
    protected function commitImpl(): bool
    {
        return true;
    }

    #[\Override]
    protected function supportsSavepoints(): bool
    {
        return true;
    }

    #[\Override]
    protected function createSavepoint(string $name): bool
    {
        return true;
    }

    #[\Override]
    protected function releaseSavepoint(string $name): bool
    {
        return true;
    }

    #[\Override]
    protected function rollbackToSavepoint(string $name): bool
    {
        return true;
    }
}
