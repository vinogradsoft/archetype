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
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;

final class CodegenEntityCacheFailureModeTest extends TestCase
{
    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testReadPathFallsBackToDbWhenEntityRegionGetThrows(): void
    {
        $client = new EntityCacheFailureTestClient(new NoopTransactionExecutor('default'));
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheFailureConcurrentRegion('users.entity', ['get']);
        $mapper = $this->createNonStrictMapper($client, $region);

        $user = $mapper->getUser(1);

        $this->assertSame(1, MapperHelper::readKey($user, 'id'));
        $this->assertSame('db-fresh', MapperHelper::readKey($user, 'name'));
        $this->assertSame(1, $client->selectCount());
        $this->assertSame(1, $region->getCalls);
        $this->assertSame(1, $region->putCalls);
    }

    public function testReadPathStillReturnsEntityWhenCacheStoreThrows(): void
    {
        $client = new EntityCacheFailureTestClient(new NoopTransactionExecutor('default'));
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheFailureConcurrentRegion('users.entity', ['put']);
        $mapper = $this->createNonStrictMapper($client, $region);

        $user = $mapper->getUser(1);

        $this->assertSame(1, MapperHelper::readKey($user, 'id'));
        $this->assertSame('db-fresh', MapperHelper::readKey($user, 'name'));
        $this->assertSame(1, $client->selectCount());
        $this->assertSame(1, $region->getCalls);
        $this->assertSame(1, $region->putCalls);
        $this->assertNull($region->get('1'));

        $secondMapper = $this->createNonStrictMapper($client, $region);
        $secondMapper->getUser(1);
        $this->assertSame(2, $client->selectCount());
    }

    public function testWritePathStillCommitsWhenPostCommitEvictThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new EntityCacheFailureTestClient($tx);

        $region = new EntityCacheFailureConcurrentRegion('users.entity', ['evict']);
        $region->put('1', ['row' => ['id' => 1, 'name' => 'stale']], 0);

        $mapper = $this->createNonStrictMapper($client, $region);
        $entity = new \Archetype\Codegen\User\ExampleCrud\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);
        $this->assertTrue($tx->commit());

        $this->assertSame(1, $client->updateCount());
        $this->assertSame(1, $region->evictCalls);
        $this->assertIsArray($region->get('1'));
    }

    public function testReadWriteRefreshStoreFailureDoesNotBreakCommit(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new EntityCacheFailureTestClient($tx);
        $client->setRow('1', ['id' => 1, 'name' => 'db-fresh']);

        $region = new EntityCacheFailureConcurrentRegion('users.rw.entity', ['put']);
        $mapper = $this->createReadWriteMapper($client, $region);

        $entity = new \Archetype\Codegen\User\ExampleCrudRw\User();
        MapperHelper::assignKey($entity, 'id', 1);
        MapperHelper::assignKey($entity, 'name', 'app-new');

        $this->assertTrue($tx->beginTransaction());
        $mapper->updateGraph($entity);
        $this->assertTrue($tx->commit());

        $this->assertSame(1, $client->updateCount());
        $this->assertSame(1, $client->selectCount());
        $this->assertSame(1, $region->putCalls);
        $this->assertNull($region->get('1'));
    }

    private function createReadWriteMapper(EntityCacheFailureTestClient $client, EntityCacheFailureConcurrentRegion $region): object
    {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\User\ExampleCrudRw\ExampleCrudRwRegistry::create(
            $registry,
            new EntityCacheFailureFactory(
                new RegionsConfiguration(0),
                $region,
                new EntityCacheFailureRegion('query.region'),
                new EntityCacheFailureTimestampRegion('timestamps')
            )
        );
    }

    private function createNonStrictMapper(EntityCacheFailureTestClient $client, EntityCacheFailureConcurrentRegion $region): object
    {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\User\ExampleCrud\ExampleCrudRegistry::create(
            $registry,
            new EntityCacheFailureFactory(
                new RegionsConfiguration(0),
                $region,
                new EntityCacheFailureRegion('query.region'),
                new EntityCacheFailureTimestampRegion('timestamps')
            )
        );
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

final class EntityCacheFailureTestClient implements Client
{
    /** @var array<string, array<string, mixed>> */
    private array $rowsById = [];
    private int $selectCount = 0;
    private int $updateCount = 0;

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

    public function updateCount(): int
    {
        return $this->updateCount;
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
        $this->updateCount++;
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

class EntityCacheFailureRegion implements Region
{
    /** @var array<string, mixed> */
    protected array $items = [];

    public int $getCalls = 0;
    public int $putCalls = 0;
    public int $evictCalls = 0;
    public int $evictAllCalls = 0;

    public function __construct(
        private readonly string $name
    ) {
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function get(string $key): mixed
    {
        $this->getCalls++;
        return $this->items[$key] ?? null;
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $this->putCalls++;
        $this->items[$key] = $value;
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->evictCalls++;
        unset($this->items[$key]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->evictAllCalls++;
        $this->items = [];
    }
}

final class EntityCacheFailureConcurrentRegion extends EntityCacheFailureRegion implements ConcurrentRegion
{
    /** @var array<string, true> */
    private array $failOn = [];

    /**
     * @param list<'get'|'put'|'evict'|'evictAll'> $failOn
     */
    public function __construct(
        string $name,
        array $failOn = []
    ) {
        parent::__construct($name);

        foreach ($failOn as $operation) {
            $this->failOn[$operation] = true;
        }
    }

    #[\Override]
    public function get(string $key): mixed
    {
        $this->getCalls++;
        if (isset($this->failOn['get'])) {
            throw new \RuntimeException('cache get failed');
        }

        return $this->items[$key] ?? null;
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $this->putCalls++;
        if (isset($this->failOn['put'])) {
            throw new \RuntimeException('cache put failed');
        }

        $this->items[$key] = $value;
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->evictCalls++;
        if (isset($this->failOn['evict'])) {
            throw new \RuntimeException('cache evict failed');
        }

        unset($this->items[$key]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->evictAllCalls++;
        if (isset($this->failOn['evictAll'])) {
            throw new \RuntimeException('cache evictAll failed');
        }

        $this->items = [];
    }

    #[\Override]
    public function lock(string $key): Lock
    {
        return new Lock('lock:' . $key, 0);
    }

    #[\Override]
    public function unlock(string $key, Lock $lock): void
    {
    }
}

final class EntityCacheFailureTimestampRegion extends EntityCacheFailureRegion implements TimestampRegion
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

final class EntityCacheFailureFactory implements L2CacheFactory
{
    public function __construct(
        private readonly RegionsConfiguration $configuration,
        private readonly Region $entityRegion,
        private readonly Region $queryRegion,
        private readonly TimestampRegion $timestampRegion
    ) {
    }

    #[\Override]
    public function getRegionsConfiguration(): RegionsConfiguration
    {
        return $this->configuration;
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
