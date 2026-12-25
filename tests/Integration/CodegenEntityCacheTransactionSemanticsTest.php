<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\Lock;
use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\QueryRevisions;
use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExampleCrudRw\User;
use Archetype\Database\AbstractDbTransactionExecutor;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;

final class CodegenEntityCacheTransactionSemanticsTest extends TestCase
{
    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public static function cacheModes(): iterable
    {
        yield 'identity only' => [false];
        yield 'with entity region' => [true];
    }

    public function testUnsupportedCachedIdIsAMissAndTheValidRowIsPublishedAgain(): void
    {
        foreach ([true, 1.0, [1]] as $invalid) {
            [$mapper, $client, , $work, $region] = $this->lookupContext(true);
            $mapper->getUser(1);
            $entry = $region->get('1');
            self::assertSame(1, $entry['row']['id']);
            $work->clearManagedState();
            $entry['meta']['id']['id'] = $entry['row']['id'] = $invalid;
            $entry['row']['name'] = 'invalid';
            $region->put('1', $entry, 0);
            $user = $mapper->getUser(1);
            self::assertSame('original', MapperHelper::readKey($user, 'name'));
            self::assertSame(2, $client->selectCount());
            self::assertSame(1, $region->get('1')['row']['id']);
            self::assertSame($user, $mapper->getUser(1));
            self::assertSame(2, $client->selectCount());
        }
    }

    /** @dataProvider cacheModes */
    public function testExplicitLookupAndOrdinarySqlHaveDifferentDeletionVisibility(bool $cached): void
    {
        [$mapper, $client, $registry, $work, $region] = $this->lookupContext($cached);
        $user = $mapper->getUser(1);
        MapperHelper::assignKey($user, 'name', 'local');
        self::assertSame($user, $mapper->getUser(1));
        self::assertSame(1, $client->selectCount());
        self::assertSame('original', $registry->getSnapshotMap()->get(User::class, '1')['name']);
        self::assertSame($user, $mapper->queryUser(1));
        self::assertSame(2, $client->selectCount());
        $client->removeRow('1');
        self::assertNull($mapper->queryUser(1));
        self::assertSame($user, $mapper->getUser(1));
        self::assertSame('local', MapperHelper::readKey($user, 'name'));
        self::assertSame(3, $client->selectCount());
        $work->clearManagedState();
        if ($cached) {
            self::assertNotNull($region->get('1'));
            $mapper->evictEntity(User::class, 1);
        }
        try {
            $mapper->getUser(1);
            self::fail('Missing entity must reach SQL after clearing caches');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('No rows returned', $e->getMessage());
        }
        self::assertSame(4, $client->selectCount());
    }

    /** @dataProvider cacheModes */
    public function testAfterCommitReaderCannotRepopulateIdentityMapFromPreCommitData(bool $cached): void
    {
        [$mapper, $client] = $this->lookupContext($cached);
        $tx = $client->getTransactionManager();
        $user = $mapper->getUser(1);
        $tx->beginTransaction();
        $seen = null;
        $tx->addAfterCommitCallback(static function () use ($mapper, &$seen): void {
            $seen = MapperHelper::readKey($mapper->getUser(1), 'name');
        });
        $tx->beginTransaction();
        $mapper->updateVisibleUser($user);
        $client->setRow('1', ['id' => 1, 'name' => 'committed']);
        $tx->commit();
        self::assertNull($seen);
        $tx->commit();
        self::assertSame('committed', $seen);
        self::assertSame('committed', MapperHelper::readKey($mapper->getUser(1), 'name'));
    }

    /** @dataProvider cacheModes */
    public function testConfirmedUpdateKeepsTheInstanceAndEvictsBeforeApplicationCallbacks(bool $cached): void
    {
        [$mapper, $client, $registry, $work, $region] = $this->lookupContext($cached);
        $tx = $client->getTransactionManager();
        $user = $mapper->getUser(1);
        MapperHelper::assignKey($user, 'name', 'committed');
        $tx->beginTransaction();
        $seen = null;
        $tx->addAfterCommitCallback(static function () use ($mapper, $region, &$seen): void {
            $seen = [$region->get('1'), $mapper->getUser(1)];
        });
        self::assertSame(1, $mapper->updateUser($user));
        $client->setRow('1', ['id' => 1, 'name' => 'committed']);
        self::assertSame(['name' => 'committed'], $registry->getSnapshotMap()->get(User::class, '1'));
        if ($cached) {
            self::assertSame('original', $region->get('1')['row']['name']);
        }
        $tx->commit();
        $work->flush();
        self::assertSame([null, $user], $seen);
        self::assertSame(1, $client->selectCount());
        self::assertSame($cached ? 1 : 0, $region->evictCount());
        self::assertSame(0, $region->evictAllCount());
    }

    /** @dataProvider cacheModes */
    public function testFilteredMutationInvalidatesOnWriteAndAgainOnRollback(bool $cached): void
    {
        [$mapper, $client, $registry, $work, $region] = $this->lookupContext($cached);
        $tx = $client->getTransactionManager();
        $user = $mapper->getUser(1);
        $other = new \stdClass();
        $registry->getIdentityMap()->put('Other', '1', $other);
        $tx->beginTransaction();
        $tx->beginTransaction();
        $mapper->updateVisibleUser($user);
        $client->setRow('1', ['id' => 1, 'name' => 'uncommitted']);
        self::assertNull($registry->getIdentityMap()->get(User::class, '1'));
        self::assertNull($registry->getSnapshotMap()->get(User::class, '1'));
        self::assertSame('uncommitted', MapperHelper::readKey($mapper->getUser(1), 'name'));
        self::assertSame(2, $client->selectCount());
        $tx->commit();
        $client->setRow('1', ['id' => 1, 'name' => 'original']);
        $tx->rollBack();
        self::assertSame('original', MapperHelper::readKey($mapper->getUser(1), 'name'));
        self::assertSame($cached ? 2 : 3, $client->selectCount());
        self::assertSame($other, $registry->getIdentityMap()->get('Other', '1'));
        if ($cached) {
            self::assertSame('original', $region->get('1')['row']['name']);
        }

        $tx->beginTransaction();
        $mapper->deleteBatch([$user]);
        $client->removeRow('1');
        self::assertNull($registry->getIdentityMap()->get(User::class, '1'));
        if ($cached) {
            self::assertNotNull($region->get('1'));
        }
        $tx->commit();
        self::assertNull($region->get('1'));
        self::assertNull($mapper->queryUser(1));
        $this->expectExceptionMessage('No rows returned');
        $mapper->getUser(1);
    }

    /** @dataProvider cacheModes */
    public function testGraphChangesAndRolledBackReadsRespectManagedState(bool $cached): void
    {
        [$mapper, $client, $registry, $work, $region] = $this->lookupContext($cached);
        $tx = $client->getTransactionManager();
        $current = $mapper->getUser(1);
        $copy = clone $current;
        MapperHelper::assignKey($copy, 'name', 'updated');
        $client->setRow('1', ['id' => 1, 'name' => 'updated']);
        $work->persist($copy);
        $work->flush();
        $updated = $mapper->getUser(1);
        self::assertSame('updated', MapperHelper::readKey($updated, 'name'));

        $tx->beginTransaction();
        $work->remove($updated);
        $work->flush(FlushOptions::joinExisting());
        self::assertNull($registry->getIdentityMap()->get(User::class, '1'));
        if ($cached) {
            self::assertNotNull($region->get('1'));
        }
        $tx->rollBack();
        self::assertSame($updated, $mapper->getUser(1));

        $tx->beginTransaction();
        $work->clearManagedState();
        $work->persistAll([$copy], static function () use ($client): void {
            $client->setRow('1', ['id' => 1, 'name' => 'temporary']);
        }, bulkThreshold: 1, flushOptions: FlushOptions::joinExisting());
        self::assertSame('temporary', MapperHelper::readKey($mapper->getUser(1), 'name'));
        $client->setRow('1', ['id' => 1, 'name' => 'updated']);
        $tx->rollBack();
        self::assertSame('updated', MapperHelper::readKey($mapper->getUser(1), 'name'));
    }

    /** @dataProvider cacheModes */
    public function testGraphInsertKeepsOtherManagedObjectsAndRollsBackTheNewKey(bool $cached): void
    {
        [$mapper, $client, $registry, $work, $region] = $this->lookupContext($cached);
        $existing = $mapper->getUser(1);
        $new = clone $existing;
        MapperHelper::assignKey($new, 'id', 2);
        $tx = $client->getTransactionManager();
        $tx->beginTransaction();
        $work->add($new);
        $work->flush(FlushOptions::joinExisting());
        self::assertSame($existing, $mapper->getUser(1));
        self::assertSame($new, $mapper->getUser(2));
        self::assertSame(1, $client->selectCount());
        $tx->rollBack();
        self::assertNull($registry->getIdentityMap()->get(User::class, '2'));
        self::assertNull($registry->getSnapshotMap()->get(User::class, '2'));
        self::assertNull($region->get('2'));
        self::assertSame($existing, $mapper->getUser(1));
        $this->expectExceptionMessage('No rows returned');
        $mapper->getUser(2);
    }

    /** @dataProvider cacheModes */
    public function testBulkCallbackInvalidatesThePreviouslyManagedInstance(bool $cached): void
    {
        [$mapper, $client, $registry, $work, $region] = $this->lookupContext($cached);
        $old = $mapper->getUser(1);
        $replacement = clone $old;
        MapperHelper::assignKey($replacement, 'name', 'new');
        $work->persistAll([$replacement], static function () use ($client): void {
            $client->setRow('1', ['id' => 1, 'name' => 'new']);
        }, bulkThreshold: 1);
        self::assertSame('new', MapperHelper::readKey($mapper->getUser(1), 'name'));
        $work->removeAll([$replacement], static function () use ($client): void {
            $client->removeRow('1');
        }, bulkThreshold: 1);
        self::assertNull($region->get('1'));
        self::assertNull($registry->getSnapshotMap()->get(User::class, '1'));
        $this->expectExceptionMessage('No rows returned');
        $mapper->getUser(1);
    }

    private function lookupContext(bool $cached): array
    {
        $tx = new EntityCacheSavepointTx('default');
        $client = new EntityCacheTestClient($tx);
        $client->setRow('1', ['id' => 1, 'name' => 'original']);
        $region = new EntityCacheConcurrentMemoryRegion('users.rw.entity');
        if ($cached) {
            $mapper = $this->createReadWriteMapper($client, $region);
        } else {
            $clients = new ClientRegistry();
            $clients->register('default', static fn(): Client => $client);
            $mapper = \Archetype\Codegen\User\ExampleCrudRw\IdentityOnlyRegistry::create($clients, new SessionContext());
        }
        $registry = new MapperRegistry([User::class => $mapper], $mapper->sessionContext());
        return [$registry->getMapper(User::class), $client, $registry, new UnitOfWork($registry, $tx), $region];
    }

    public function testFilteredSelectAlwaysExecutesEvenWithWarmIdentityAndEntityCaches(): void
    {
        $client = new EntityCacheTestClient(new NoopTransactionExecutor('default'));
        $client->setRow('1', ['id' => 1, 'name' => 'hidden', 'visible' => 0]);
        $region = new EntityCacheConcurrentMemoryRegion('users.rw.entity');
        $mapper = $this->createReadWriteMapper($client, $region);
        $user = $mapper->getUser(1);
        self::assertSame($user, $mapper->getUser(1));
        self::assertSame(1, $client->selectCount());
        self::assertIsArray($region->get('1'));

        self::assertNull($mapper->getVisibleUser(1));
        $freshMapper = $this->createReadWriteMapper($client, $region);
        self::assertNull($freshMapper->getVisibleUser(1));
        self::assertSame(3, $client->selectCount());
        $freshMapper->getUser(1);
        self::assertSame(3, $client->selectCount());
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
            $this->createStub(QueryRevisions::class)
        );

        return \Archetype\Codegen\User\ExampleCrudRw\ExampleCrudRwRegistry::create(
            $registry, new SessionContext(), $cacheFactory,
        );
    }

    private function createNonStrictMapper(EntityCacheTestClient $client, EntityCacheConcurrentMemoryRegion $region): object
    {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        $cacheFactory = new EntityCacheTestFactory(
            new RegionsConfiguration(0),
            $region,
            new EntityCacheMemoryRegion('query.region'),
            $this->createStub(QueryRevisions::class)
        );

        return \Archetype\Codegen\User\ExampleCrud\ExampleCrudRegistry::create(
            $registry, new SessionContext(), $cacheFactory,
        );
    }

    private static function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $output = new GeneratedFiles();

        foreach ([
            'tests/fixtures/xml/codegen/codegen-user-entity-cache.xml',
            'tests/fixtures/xml/codegen/codegen-user-entity-cache-readwrite.xml',
        ] as $relative) {
            $path = ProjectRoot::path($relative);
            if (!is_file($path)) {
                throw new \RuntimeException("Fixture not found: {$relative}");
            }
            $mapping = $compiler->compileFile($path);
            $output->add($mapping->symbols->mapper, $generator->generate($mapping)->all());
        }

        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-entity-cache-readwrite.xml'));
        $draft = (new MapperXmlParser())->parseDraft(preg_replace('/\s+cache(Usage|Region)="[^"]+"/', '', $xml));
        $draft->mapper->setClassPrefix('IdentityOnly');
        $mapping = (new MappingCompiler())->compileDraft($draft);
        $output->add($mapping->symbols->mapper, $generator->generate($mapping)->all());

        GeneratedClasses::load($output);

        self::$generated = true;
    }
}

final class EntityCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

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

    public function removeRow(string $id): void
    {
        unset($this->rowsById[$id]);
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
        if (str_contains($query, 'AND visible = 1') && ($row['visible'] ?? 0) !== 1) {
            return [];
        }
        return [$row];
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

final class EntityCacheTestFactory implements L2CacheFactory
{
    public function __construct(
        private readonly RegionsConfiguration $regionsConfiguration,
        private readonly Region $entityRegion,
        private readonly Region $queryRegion,
        private readonly QueryRevisions $queryRevisions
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
    public function getQueryRevisions(): QueryRevisions
    {
        return $this->queryRevisions;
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
