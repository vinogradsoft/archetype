<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\CacheWrites;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\Project;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\User;
use Archetype\Database\Client;
use Archetype\Database\PdoClient;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\CachePublication;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface VariadicCacheWrites extends CacheWrites
{
    public function moveProjects(...$__written): int;
}

final class HookedBatchProject
{
    public ?\Closure $onId = null;
    public ?\Closure $onOwner = null;
    public int $readsUntilHook = 1;
    public int $id = 41 {
        get => $this->onId === null ? $this->id : ($this->onId)($this->id);
    }
    public ?int $userId = 8 {
        get {
            if ($this->onOwner !== null && --$this->readsUntilHook === 0) {
                $action = $this->onOwner;
                $this->onOwner = null;
                $action();
            }
            return $this->userId;
        }
    }
    public string $name = 'moved';
}

interface HookedBatchWrites
{
    public function users(): array;
    public function projects(int $userId): array;
    public function project(int $id): ?HookedBatchProject;
    public function owner(int $id): ?int;
    public function insertUser(User $user): void;
    public function insertProject(HookedBatchProject $project): void;
    public function updateProject(HookedBatchProject $project, array $fields): int;
    public function moveProjects(iterable $items): int;
    public function deleteProject(int $id): int;
    public function deleteProjectsByUser(int $id): int;
}

interface SplitCacheWrites extends CacheWrites
{
    public function logProject(Project $project): void;
}

interface BatchCacheWrites extends CacheWrites
{
    public function insertProjects(iterable $items): int;

    public function deleteProjects(iterable $items): int;

    public function detachProjects(iterable $items): int;

    public function deleteUser(int $id): int;
}

#[Mapper('Test\Generated\PlainAttributeWrites', client: '0')]
interface PlainAttributeWrites
{
    #[Update('UPDATE cache_projects SET name = #{name} WHERE id = #{id}')]
    public function rename(int $id, string $name): int;
}

/**
 * @group security
 * @requires extension pdo_sqlite
 */
final class CodegenCachePublicationTest extends TestCase
{
    private string $path;
    private PdoClient $db;
    private PdoClient $peer;
    private ArrayL2CacheFactory $cache;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'archetype-cache-');
        $access = new SqliteAccess([], 'sqlite:' . $this->path);
        $this->db = new PdoClient($access);
        $this->peer = new PdoClient($access);
        CachePublication::seed($this->db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
    }

    protected function tearDown(): void
    {
        $tx = $this->db->getTransactionManager();
        while ($tx->getLevel() > 0) {
            $tx->rollBack();
        }
        unlink($this->path);
    }

    private function publication(?string $registry = null, ?Client $client = null): CachePublication
    {
        return new CachePublication(
            $this->db, $this->peer, $this->cache, $this->cache, $registry ?? CachePublication::registry(), $client,
        );
    }

    /** Expose only the base transaction contract, keeping the real connection and savepoints. */
    private function withoutHooks(): Client
    {
        $tx = $this->createStub(TransactionExecutor::class);
        $real = $this->db->getTransactionManager();
        foreach (get_class_methods(TransactionExecutor::class) as $method) {
            $tx->method($method)->willReturnCallback([$real, $method]);
        }
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        foreach (['select', 'insert', 'update', 'delete'] as $method) {
            $client->method($method)->willReturnCallback([$this->db, $method]);
        }
        return $client;
    }

    public static function managedWrites(): iterable
    {
        foreach (['insert', 'update', 'partial', 'delete', 'owned', 'orphan', 'by owner', 'batch', 'callback'] as $case) {
            yield $case => [$case, false];
        }
        foreach (['direct insert', 'direct delete', 'direct batch', 'by owner', 'partial'] as $case) {
            yield "collection only {$case}" => [$case, true];
        }
    }

    /** @dataProvider managedWrites */
    public function testActiveClientWithoutHooksFailsBeforeWriting(string $operation, bool $collectionOnly): void
    {
        $changes = [' cacheTtl="120" cacheRegion="projects.owner"' => ''];
        if ($collectionOnly) {
            $changes['cacheUsage="read_write" cacheRegion="projects.entity"'] = '';
            $changes['lookup="primaryKey"'] = 'lookup="cache"';
        }
        $registry = CachePublication::registry($collectionOnly ? 'ListsOnly' : 'NoQueries', $changes);
        $case = $this->publication($registry, $this->withoutHooks());
        $case->assertCommittedRows();
        $project = CachePublication::project(41, 8, 'changed');
        $new = CachePublication::project(44, 7, 'new');
        $user = CachePublication::user(7, $project);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $work = $case->work;
            match ($operation) {
                'direct insert' => $case->writer->insertProject($new),
                'direct delete' => $case->writer->deleteProject(41),
                'direct batch' => $case->writer->moveProjects([$project]),
                'insert' => $work->add($new),
                'update' => $work->persist($project),
                'partial' => $work->markDirty($project, ['userId' => true]),
                'delete' => $work->remove($project),
                'owned' => $work->add(CachePublication::user(11, CachePublication::project(44, 11, 'new'))),
                'orphan' => $work->removeOrphans($user, 'projects', [$project]),
                'by owner' => $work->removeOrphansByOwner($user, 'projects'),
                'batch' => $work->persist($user),
                'callback' => $work->persistAll(
                    [$project], fn() => $this->db->update("UPDATE cache_projects SET name = 'changed' WHERE id = 41"),
                    bulkThreshold: 1, flushOptions: FlushOptions::joinExisting(),
                ),
            };
            $work->flush(FlushOptions::joinExisting());
            self::fail('An active transaction needs hooks before the first managed write.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction hooks', $error->getMessage());
        }
        self::assertSame([], array_values(array_diff(array_column($case->sql, 0), ['select'])));
        self::assertSame(1, $tx->getLevel());
        self::assertSame(0, array_sum($case->log->summary()));
        self::assertTrue($tx->rollBack());
        $case->assertCommittedRows();
    }

    public static function manualBatches(): iterable
    {
        yield 'update' => [false, 'commit'];
        yield 'delete' => [true, 'commit'];
        yield 'rollback' => [false, 'rollback'];
        yield 'no hooks' => [false, 'reject'];
    }

    /** @dataProvider manualBatches */
    public function testCustomCallbackCoversOtherRegisteredEntityRegions(bool $delete, string $finish): void
    {
        $changes = [
            ' cacheTtl="120" cacheRegion="projects.owner"' => '',
            ' cacheUsage="read_write" cacheRegion="projects.lists"' => '',
        ];
        $uncached = CachePublication::registry('ManualWriter', $changes + [
            ' cacheUsage="read_write" cacheRegion="projects.entity"' => '',
        ]);
        $cached = CachePublication::registry('ManualReader', $changes);
        $client = $finish === 'reject' ? $this->withoutHooks() : $this->db;
        $case = $this->publication($uncached, $client);
        $cached::create(CachePublication::clients($client), $case->context, $this->cache, $case->log);
        $reader = fn() => $cached::create(CachePublication::clients($this->peer), new SessionContext(), $this->cache);
        self::assertSame('one', $reader()->project(41)->name);
        self::assertTrue($reader()->containsEntity(Project::class, 41));
        $tx = $client->getTransactionManager();
        $tx->beginTransaction();
        try {
            $method = $delete ? 'removeAll' : 'persistAll';
            $case->work->{$method}(
                [CachePublication::project(41, 7, 'changed')],
                fn() => $delete ? $this->db->delete('DELETE FROM cache_projects WHERE id = 41')
                    : $this->db->update("UPDATE cache_projects SET name = 'changed' WHERE id = 41"),
                bulkThreshold: 1, flushOptions: FlushOptions::joinExisting(),
            );
            self::assertNotSame('reject', $finish);
        } catch (\LogicException $error) {
            self::assertSame('reject', $finish);
            self::assertStringContainsString('transaction hooks', $error->getMessage());
            self::assertSame([], $case->sql);
        }
        self::assertSame('one', $reader()->project(41)->name);
        self::assertSame(0, $case->log->summary()['regionEvictions']);
        $commit = $finish === 'commit';
        self::assertTrue($commit ? $tx->commit() : $tx->rollBack());
        $expected = $commit ? ($delete ? null : 'changed') : 'one';
        self::assertSame($expected, $this->peer->select('SELECT name FROM cache_projects WHERE id = 41')[0]['name'] ?? null);
        self::assertSame($expected, $reader()->project(41)?->name);
        self::assertSame((int)$commit, $case->log->regionSummary(CachePublication::ENTITY)['regionEvictions']);
        $case->assertNoReplay();
    }

    public function testCustomSqlAlongsideGraphWritesStillInvalidatesTheWholeEntityRegion(): void
    {
        $registry = CachePublication::registry('MixedCallback', [
            ' cacheTtl="120" cacheRegion="projects.owner"' => '',
            ' cacheUsage="read_write" cacheRegion="projects.lists"' => '',
        ]);
        $case = $this->publication($registry);
        $case->assertCommittedRows();
        $items = [CachePublication::project(41, 7, 'graph'), CachePublication::project(42, 8, 'manual')];
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $case->work->persistAll($items, function (array $batch) use ($case): void {
            $case->writer->updateGraph($batch[0], ['name' => true]);
            $this->db->update("UPDATE cache_projects SET name = 'manual' WHERE id = 42");
        }, bulkThreshold: 1, flushOptions: FlushOptions::joinExisting());
        self::assertSame(0, $case->log->summary()['regionEvictions']);
        $case->assertCommittedRows();
        self::assertTrue($tx->commit());
        self::assertSame(1, $case->log->regionSummary(CachePublication::ENTITY)['regionEvictions']);
        self::assertSame(['graph', 'manual', 'three'], array_column($this->peer->select('SELECT name FROM cache_projects ORDER BY id'), 'name'));
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public function testChildClientIsCheckedBeforeTheOwnerInsert(): void
    {
        $registry = CachePublication::registry('ChildClient', [
            ' cacheTtl="120" cacheRegion="projects.owner"' => '',
            'lookup="primaryKey"' => 'lookup="cache"',
            '<insert id="insertProject"' => '<insert id="insertProject" client="other"',
        ]);
        $clients = CachePublication::clients($this->db);
        $other = $this->withoutHooks();
        $clients->register('other', static fn() => $other);
        $context = new SessionContext();
        $writer = $registry::create($clients, $context, $this->cache);
        $user = CachePublication::user(11, CachePublication::project(44, 11, 'new'));
        $tx = $this->db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([$user::class => $writer], $context), $tx);
        $work->add($user);
        $tx->beginTransaction();
        try {
            $work->flush(FlushOptions::joinExisting());
            self::fail('The child client has no hooks.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction hooks', $error->getMessage());
        }
        self::assertSame([], $this->db->select('SELECT id FROM cache_users WHERE id = 11'));
        self::assertTrue($tx->rollBack());
    }

    public static function splitWriters(): iterable
    {
        yield 'independent transactions' => [true, false];
        yield 'one executor under two names' => [true, true];
        yield 'autocommit' => [false, false];
    }

    /** @dataProvider splitWriters */
    public function testOneManagedInsertWithTwoSqlClients(bool $active, bool $alias): void
    {
        $registry = CachePublication::registry('SplitWriter', [
            CacheWrites::class => SplitCacheWrites::class,
            'insert="insertProject"' => 'insert="insertProject,logProject"',
            'lookup="primaryKey"' => 'lookup="cache"',
            'cacheUsage="read_write" cacheRegion="projects.lists"' => '',
            '</mapper>' => '<insert id="logProject" client="0">INSERT INTO inserted_ids VALUES (#{project.id})</insert></mapper>',
        ]);
        $this->db->update('CREATE TABLE inserted_ids (id INT PRIMARY KEY)');
        $clients = CachePublication::clients($this->db);
        $clients->register('0', fn() => $alias ? $this->db : $this->peer);
        $context = new SessionContext();
        $writer = $registry::create($clients, $context, $this->cache);
        $tx = $this->db->getTransactionManager();
        if ($active) {
            $tx->beginTransaction();
        }
        $project = CachePublication::project(44, 7, 'new');
        if ($active && !$alias) {
            try {
                $writer->insertGraph($project);
                self::fail('A single snapshot cannot follow independent commits.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('common transaction executor', $error->getMessage());
            }
            self::assertSame([], $this->db->select('SELECT id FROM cache_projects WHERE id = 44'));
            self::assertSame([], $this->db->select('SELECT id FROM inserted_ids'));
            self::assertTrue($tx->rollBack());
            // The parent uses autocommit, only the child's second client is active.
            $other = $this->peer->getTransactionManager();
            $other->beginTransaction();
            try {
                $writer->insertGraph(CachePublication::user(11, $project));
                self::fail('Reject the split child before inserting the parent.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('common transaction executor', $error->getMessage());
            } finally {
                $other->rollBack();
            }
            self::assertSame([], $this->db->select('SELECT id FROM cache_users WHERE id = 11'));
            return;
        }
        $writer->insertGraph($project);
        self::assertSame($project, $context->identityMap->get(Project::class, '44'));
        if ($active) {
            self::assertSame([], $this->peer->select('SELECT id FROM inserted_ids'));
            self::assertTrue($tx->commit());
        }
        self::assertSame([['id' => 44]], $this->peer->select('SELECT id FROM inserted_ids'));
        self::assertSame([['id' => 44]], $this->peer->select('SELECT id FROM cache_projects WHERE id = 44'));
    }

    private static function batchRegistry(string $name, array $changes = [], string $client = 'default'): string
    {
        return CachePublication::registry($name, $changes + [
            CacheWrites::class => BatchCacheWrites::class,
            'insert="insertUser"' => 'insert="insertUser" delete="deleteUser"',
            'batchChunk="3"' => 'batchChunk="2" insertBatch="insertProjects" insertBatchParam="items"
                deleteBatch="deleteProjects" deleteBatchParam="items"',
            '</mapper>' => strtr(<<<XML
              <insert id="insertProjects" bulkParam="items" client="{$client}">
                INSERT INTO cache_projects (id, user_id, name) VALUES (#{items.id}, #{items.userId}, #{items.name})
              </insert>
              <delete id="deleteProjects" bulkParam="items">
                DELETE FROM cache_projects WHERE id = #{items.id}
              </delete>
              <update id="detachProjects" bulkParam="items">
                UPDATE cache_projects SET user_id = NULL WHERE id = #{items.id}
              </update>
              <delete id="deleteUser">DELETE FROM cache_users WHERE id = #{id}</delete>
            </mapper>
            XML, $changes),
        ]);
    }

    public static function mismatchedChunkKeys(): iterable
    {
        yield 'insert owner' => ['insertProjects', 'VALUES (#{items.id}, #{items.id}, #{items.name})'];
        yield 'insert identity' => ['insertProjects', 'VALUES (#{items.id} + 1, #{items.userId}, #{items.name})'];
        yield 'delete identity' => ['deleteProjects', 'DELETE FROM cache_projects WHERE id = #{items.id} + 1'];
    }

    /** @dataProvider mismatchedChunkKeys */
    public function testOwnedBulkWritesCannotRedirectPreparedKeys(string $statement, string $sql): void
    {
        $original = $statement === 'insertProjects'
            ? 'VALUES (#{items.id}, #{items.userId}, #{items.name})'
            : 'DELETE FROM cache_projects WHERE id = #{items.id}';
        try {
            self::batchRegistry('ShiftedChunks', [$original => $sql]);
            self::fail('A chunk could dispatch SQL for another identity or list');
        } catch (MappingException $error) {
            self::assertSame($statement, $error->statementId);
            self::assertStringContainsString('projects', $error->description);
        }
    }

    public function testBatchInsertCannotRefreshThroughADifferentClient(): void
    {
        $registry = self::batchRegistry('OtherBatchWriter', [
            'lookup="primaryKey"' => 'lookup="cache"',
            '<insert id="insertUser"' => '<insert id="insertUser" client="writer"',
            'cacheUsage="read_write" cacheRegion="projects.lists"' => '',
        ], 'writer');
        $other = new PdoClient(new SqliteAccess([]));
        CachePublication::seed($other);
        $clients = CachePublication::clients($other);
        $clients->register('writer', fn() => $this->db);
        $writer = $registry::create($clients, new SessionContext(), $this->cache);
        $tx = $other->getTransactionManager();
        $tx->beginTransaction();
        try {
            $other->insert("INSERT INTO cache_projects VALUES (44, 9, 'draft')");
            $writer->insertGraph(CachePublication::user(11, CachePublication::project(44, 11, 'new')));
            self::assertFalse($writer->containsEntity(Project::class, 44));
            self::assertSame('new', $this->peer->select('SELECT name FROM cache_projects WHERE id = 44')[0]['name']);
        } finally {
            $tx->rollBack();
        }
    }

    public function testOwnerInsertInvalidatesItsOwnListEvenWithoutChildren(): void
    {
        $registry = self::batchRegistry('OwnedChunks');
        $case = $this->publication($registry);
        $case->warm();
        $case->writer->insertGraph(CachePublication::user(11));
        self::assertSame(['insert'], array_column($case->sql, 0));
        self::assertSame(1, $case->log->regionSummary(CachePublication::LISTS)['evictions']);
        $case->assertCommittedRows();
    }

    public function testSuccessfulInsertChunksPublishOnceEachAndKeepConfirmedSnapshots(): void
    {
        $registry = self::batchRegistry('OwnedChunks');
        $case = $this->publication($registry);
        $case->warm();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $items = [
            CachePublication::project(44, 11, 'four'),
            CachePublication::project(45, 11, 'five'),
            CachePublication::project(46, 11, 'six'),
        ];
        $case->writer->insertGraph(CachePublication::user(11, ...$items));
        self::assertSame(['insert', 'insert', 'insert', 'insert'], array_column($case->sql, 0));
        foreach ($items as $project) {
            self::assertSame($project, $case->context->identityMap->get(Project::class, (string)$project->id));
            self::assertNotNull($case->context->snapshotMap->get(Project::class, (string)$project->id));
        }
        self::assertSame(0, $case->log->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(3, $case->log->regionSummary(CachePublication::ENTITY)['puts']);
        // The parent INSERT and two independent child chunks.
        self::assertSame(1 + 2, $case->log->regionSummary(CachePublication::LISTS)['evictions']);
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public function testFailedInsertChunkDoesNotConfirmAnyProposedSnapshot(): void
    {
        $registry = self::batchRegistry('OwnedChunks');
        $case = $this->publication($registry);
        $case->warm();
        $user = CachePublication::user(11,
            CachePublication::project(44, 11, 'four'),
            CachePublication::project(45, 11, 'three'),
            CachePublication::project(46, 11, 'six'),
        );
        try {
            $case->writer->insertGraph($user);
            self::fail('Duplicate name in the second position.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame(['insert', 'insert', 'insert'], array_column($case->sql, 0));
        self::assertSame([['id' => 44]], $this->peer->select('SELECT id FROM cache_projects WHERE user_id = 11'));
        foreach ($user->projects as $project) {
            self::assertNull($case->context->identityMap->get(Project::class, (string)$project->id));
            self::assertNull($case->context->snapshotMap->get(Project::class, (string)$project->id));
        }
        self::assertSame(0, $case->log->regionSummary(CachePublication::ENTITY)['puts']);
        self::assertSame(1 + 1, $case->log->regionSummary(CachePublication::LISTS)['evictions']);
        $case->assertCommittedRows();
    }

    public function testDeleteBatchDeduplicatesRepeatedIdsAndSkipsZeroRows(): void
    {
        $registry = self::batchRegistry('OwnedChunks');
        $case = $this->publication($registry);
        $case->warm();
        $item = $case->writer->project(41);
        $case->writer->removeOrphans(CachePublication::user(7), 'projects', [$item, $item]);
        self::assertSame(2, array_count_values(array_column($case->sql, 0))['delete']);
        self::assertSame([], $this->peer->select('SELECT id FROM cache_projects WHERE id = 41'));
        self::assertNull($case->context->identityMap->get(Project::class, '41'));
        self::assertNull($case->context->snapshotMap->get(Project::class, '41'));
        self::assertSame(1, $case->log->regionSummary(CachePublication::ENTITY)['evictions']);
        $case->assertListsEvicted([7]);
        $case->assertCommittedRows();
    }

    public function testDetachBatchPublishesThePreviousOwnerOnlyAfterCommit(): void
    {
        $registry = self::batchRegistry('DetachChunks', [
            'orphanRemoval="true" orphanRemovalByOwner="deleteProjectsByUser"' => 'deleteMode="detach"
                detachBatch="detachProjects" detachBatchParam="items"',
            'batchChunk="3"' => 'batchChunk="2"',
        ]);
        $case = $this->publication($registry);
        $case->warm();
        $stamp = $case->revision();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $case->writer->deleteGraph(CachePublication::user(7, $case->writer->project(41)));
        $case->assertPending();
        self::assertTrue($tx->commit());
        self::assertNotSame($stamp, $case->revision());
        self::assertSame([['user_id' => null]], $this->peer->select('SELECT user_id FROM cache_projects WHERE id = 41'));
        self::assertSame([], $this->peer->select('SELECT id FROM cache_users WHERE id = 7'));
        self::assertFalse($case->reader()->containsCollection(CachePublication::RELATION, ['userId' => 7]));
        $case->assertCommittedRows();
    }

    public function testRefreshCannotPublishRowsFromTheNextTransaction(): void
    {
        $case = $this->publication();
        $case->warm();
        $tx = $this->db->getTransactionManager();
        self::assertInstanceOf(TransactionHookExecutor::class, $tx);
        $tx->beginTransaction();
        $tx->addAfterCommitCallback(function () use ($tx): void {
            $tx->beginTransaction();
            $this->db->update('UPDATE cache_projects SET user_id = 9 WHERE id = 41');
        }, synchronize: true);
        $case->work->markDirty(CachePublication::project(41, 8, 'one'), ['userId' => true]);
        $case->work->flush(FlushOptions::joinExisting());
        self::assertTrue($tx->commit());
        self::assertSame(1, $tx->getLevel());
        self::assertSame(9, $this->db->select('SELECT user_id FROM cache_projects WHERE id = 41')[0]['user_id']);
        self::assertSame(8, $this->peer->select('SELECT user_id FROM cache_projects WHERE id = 41')[0]['user_id']);
        self::assertSame(8, $case->reader()->project(41)->userId);
        self::assertTrue($tx->rollBack());
        $case->assertCommittedRows();
    }

    public function testAutocommitWithoutHooksStillRefreshesTheGraph(): void
    {
        $case = $this->publication(client: $this->withoutHooks());
        $case->warm();
        $case->work->add(CachePublication::project(44, 7, 'new'));
        $case->work->flush(FlushOptions::withoutTransaction());
        self::assertSame(['insert', 'select'], array_column($case->sql, 0));
        self::assertTrue($case->reader()->containsEntity(Project::class, 44));
        $case->assertCommittedRows();
    }

    public function testUnmanagedWritesNeedNoHooksInEitherFormat(): void
    {
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft(<<<'XML'
<mapper namespace="Test\Generated\PlainXmlWrites" interface="Test\Integration\PlainAttributeWrites">
    <update id="rename" client="0">UPDATE cache_projects SET name = #{name} WHERE id = #{id}</update>
</mapper>
XML);
        self::assertSame('0', $compiler->validateDraft($draft)->getStatement('rename')->client);
        self::assertSame('0', $compiler->validateAttributes(PlainAttributeWrites::class)->getStatement('rename')->client);
        $client = $this->withoutHooks();
        $clients = CachePublication::clients($this->peer);
        $clients->register('0', static fn() => $client);
        $tx = $this->db->getTransactionManager();
        foreach ([$compiler->compileDraft($draft), $compiler->compileAttributes(PlainAttributeWrites::class)] as $mapping) {
            $files = (new StubGenerator())->generate($mapping);
            GeneratedClasses::load($files);
            foreach ($files->all() as $source) {
                self::assertStringNotContainsString('activeHooks(', $source);
            }
            $mapper = $mapping->symbols->registry::create($clients, new SessionContext());
            $tx->beginTransaction();
            self::assertSame(1, $mapper->rename(41, 'renamed'));
            self::assertSame('renamed', $this->db->select('SELECT name FROM cache_projects WHERE id = 41')[0]['name']);
            self::assertTrue($tx->rollBack());
        }
    }

    public function testEmptyGraphWithoutOwnStatementDoesNotNeedHooks(): void
    {
        $case = $this->publication(client: $this->withoutHooks());
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $case->writer->updateGraph(CachePublication::user(7));
        self::assertSame([], $case->writer->updateGraph(CachePublication::project(41, 8, 'one'), []));
        self::assertSame(0, $case->writer->moveProjects([]));
        self::assertSame(0, $case->writer->moveProjects(new \EmptyIterator()));
        self::assertSame([], $case->sql);
        self::assertSame(0, array_sum($case->log->summary()));
        self::assertTrue($tx->commit());
    }

    public function testChangedIdDuringLookupCannotRedirectABatchToAnUnpreparedOwner(): void
    {
        $case = $this->publication();
        $case->warm();
        $first = CachePublication::project(41, 8, 'move');
        $this->db->setLogger(static function (string $kind, string $sql, ?array $params) use ($first): void {
            if ($kind === 'select' && $params === ['id' => 42]) {
                $first->id = 43;
            }
        });
        $failure = null;
        try {
            $case->writer->moveProjects([$first, CachePublication::project(42, 7, 'second')]);
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        self::assertNotNull($failure);
        self::assertStringContainsString('key changed', $failure->getMessage());
        self::assertSame('three', $this->peer->select('SELECT name FROM cache_projects WHERE id = 43')[0]['name']);
        $case->assertListsEvicted([]);
        $case->assertCommittedRows();
    }

    public static function graphBindings(): iterable
    {
        foreach ([true, false] as $lists) {
            $mode = $lists ? 'with lists' : 'entity only';
            yield "identity {$mode}" => [$lists, 'identity'];
            yield "transaction {$mode}" => [$lists, 'transaction'];
            yield "savepoint {$mode}" => [$lists, 'savepoint'];
            yield "stable {$mode}" => [$lists, 'stable'];
        }
    }

    public static function changedSingleKeys(): iterable
    {
        foreach (['direct', 'update', 'insert'] as $path) {
            yield "{$path} changes owner during binding" => [$path, 'owner'];
            yield "{$path} changes identity" => [$path, 'id'];
            if ($path !== 'insert') {
                yield "{$path} changes identity only on second read" => [$path, 'lookup'];
            }
        }
    }

    /** @dataProvider changedSingleKeys */
    public function testSingleWriteCannotChangeThePreparedKeyDuringBinding(string $path, string $key): void
    {
        $case = $this->publication(CachePublication::registry('HookedLists', [
            CacheWrites::class => HookedBatchWrites::class, Project::class => HookedBatchProject::class,
        ]));
        $case->reader()->users();
        $stamp = $case->revision();
        $item = new HookedBatchProject();
        $item->id = $path === 'insert' ? 44 : 41;
        if ($key === 'owner') {
            $item->readsUntilHook = 2;
            $item->onOwner = static fn() => $item->userId = 9;
        } else {
            $reads = 0;
            $item->onId = static function (int $id) use (&$reads, $key): int {
                ++$reads;
                return $reads === 1 || ($key === 'lookup' && $reads > 2) ? $id : 43;
            };
        }
        $failure = null;
        try {
            match ($path) {
                'insert' => $case->writer->insertGraph($item),
                'update' => $case->writer->updateGraph($item, ['userId' => true]),
                'direct' => $case->writer->updateProject($item, ['userId' => true]),
            };
        } catch (\RuntimeException|\LogicException $error) {
            $failure = $error;
        }
        self::assertSame([], array_diff(array_column($case->sql, 0), ['select']));
        self::assertNotContains(43, array_column(array_column($case->sql, 2), 'id'));
        self::assertNotNull($failure);
        self::assertStringContainsString('changed', $failure->getMessage());
        self::assertSame($stamp, $case->revision());
        self::assertNull($case->reader()->project(44));
        self::assertSame(7, $case->reader()->project(41)->userId);
        self::assertSame(9, $case->reader()->project(43)->userId);
        $case->assertListsEvicted([]);
    }

    public static function graphMoves(): iterable
    {
        yield 'insert' => [44];
        yield 'update' => [41];
    }

    /** @dataProvider graphMoves */
    public function testGraphTakesTheOwnerFromItsSnapshotAndConfirmsItAtBinding(int $id): void
    {
        $case = $this->publication(CachePublication::registry('HookedLists', [
            CacheWrites::class => HookedBatchWrites::class, Project::class => HookedBatchProject::class,
        ]));
        $case->reader()->users();
        $item = new HookedBatchProject();
        $item->id = $id;
        $item->readsUntilHook = 3;
        $item->onOwner = static function (): void {
            self::fail('The collection key must not read the getter again.');
        };
        if ($id === 44) {
            $case->writer->insertGraph($item);
        } else {
            $case->writer->updateGraph($item, ['userId' => true]);
        }
        self::assertSame(1, $item->readsUntilHook);
        self::assertSame(8, $case->reader()->project($id)->userId);
        self::assertContains($id, array_column($case->reader()->users()[1]->projects, 'id'));

        $item->onOwner = null;
        $item->userId = 9;
        $case->writer->updateGraph($item, ['userId' => true]);
        $lists = $case->reader()->users();
        self::assertSame([42], array_column($lists[1]->projects, 'id'));
        self::assertContains($id, array_column($lists[2]->projects, 'id'));
        self::assertSame(9, $case->reader()->project($id)->userId);
    }

    public static function maskedWrites(): iterable
    {
        yield 'direct' => [false];
        yield 'graph' => [true];
    }

    /** @dataProvider maskedWrites */
    public function testOwnerOutsideTheMaskDoesNotChangeTheListOrTheNextMove(bool $graph): void
    {
        $case = $this->publication(CachePublication::registry('HookedLists', [
            CacheWrites::class => HookedBatchWrites::class, Project::class => HookedBatchProject::class,
        ]));
        $case->reader()->users();
        $item = new HookedBatchProject();
        $item->userId = 9;
        $write = $graph ? $case->writer->updateGraph(...) : $case->writer->updateProject(...);
        $write($item, ['name' => true]);
        $case->assertListsEvicted([7]);
        self::assertSame(7, $case->reader()->project(41)->userId);
        self::assertSame('moved', $case->reader()->project(41)->name);
        self::assertSame([41], array_column($case->reader()->users()[0]->projects, 'id'));

        $item->userId = 8;
        $write($item, ['userId' => true]);
        self::assertSame(8, $case->reader()->project(41)->userId);
        $lists = $case->reader()->users();
        self::assertSame([], $lists[0]->projects);
        self::assertSame([41, 42], array_column($lists[1]->projects, 'id'));
        self::assertSame([43], array_column($lists[2]->projects, 'id'));
    }

    public static function singleWriteHooks(): iterable
    {
        yield 'snapshot before insert' => ['insert', 1];
        yield 'binding before insert' => ['insert', 2];
        yield 'binding before update' => ['update', 2];
        yield 'owner before direct update' => ['direct', 1];
        yield 'binding before direct update' => ['direct', 2];
    }

    /** @dataProvider singleWriteHooks */
    public function testPropertyHookCannotMoveASingleWriteOutOfItsPreparedScope(string $path, int $read): void
    {
        $case = $this->publication(CachePublication::registry('HookedLists', [
            CacheWrites::class => HookedBatchWrites::class, Project::class => HookedBatchProject::class,
        ]));
        $case->reader()->users();
        $case->reader()->project(41);
        $stamp = $case->revision();
        $tx = $this->db->getTransactionManager();
        $item = new HookedBatchProject();
        $item->id = $path === 'insert' ? 44 : 41;
        $item->readsUntilHook = $read;
        $item->onOwner = static fn() => $tx->beginTransaction();
        try {
            match ($path) {
                'insert' => $case->writer->insertGraph($item),
                'update' => $case->writer->updateGraph($item, ['userId' => true]),
                'direct' => $case->writer->updateProject($item, ['userId' => true]),
            };
            self::fail('A getter moved the write into a new transaction.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame(1, $tx->getLevel());
        self::assertSame([], array_diff(array_column($case->sql, 0), ['select']));
        self::assertSame(0, $case->log->summary()['evictions']);
        self::assertSame(0, $case->log->summary()['regionEvictions']);
        self::assertTrue($tx->rollBack());
        self::assertSame($stamp, $case->revision());
        self::assertSame(7, $case->reader()->project(41)->userId);
        self::assertNull($case->reader()->project(44));
        $case->assertListsEvicted([]);
        $case->assertNoReplay();
    }

    /** @dataProvider graphBindings */
    public function testGraphIdentityAndItsTransactionStayPinnedUntilBinding(bool $lists, string $effect): void
    {
        $changes = [CacheWrites::class => HookedBatchWrites::class, Project::class => HookedBatchProject::class];
        if (!$lists) {
            $changes['cacheUsage="read_write" cacheRegion="projects.lists"'] = '';
        }
        $case = $this->publication(CachePublication::registry($lists ? 'HookedLists' : 'HookedEntities', $changes));
        $reader = $case->reader();
        self::assertSame(7, $reader->project(41)->userId);
        self::assertSame(9, $reader->project(43)->userId);
        $reader->users();
        $stamp = $case->revision();
        $tx = $this->db->getTransactionManager();
        $item = new HookedBatchProject();
        if ($effect === 'identity') {
            $reads = 0;
            $item->onId = static function (int $id) use (&$reads): int {
                return ++$reads === 1 ? $id : 43;
            };
        } elseif ($effect !== 'stable') {
            if ($effect === 'savepoint') {
                $tx->beginTransaction();
            }
            $item->onOwner = static fn() => $tx->beginTransaction();
        }
        $owner = CachePublication::user(7);
        $owner->projects = [$item];
        $failure = null;
        try {
            $case->writer->updateGraph($owner);
        } catch (\LogicException|\RuntimeException $error) {
            $failure = $error;
        }
        if ($effect !== 'stable') {
            self::assertNotNull($failure);
            self::assertStringContainsString($effect === 'identity' ? 'key changed' : 'transaction level', $failure->getMessage());
            self::assertNotContains('update', array_column($case->sql, 0));
            self::assertSame(0, $case->log->regionSummary(CachePublication::ENTITY)['evictions']);
            while ($tx->getLevel() > 0) {
                self::assertTrue($tx->commit());
            }
            self::assertSame($stamp, $case->revision());
        } else {
            self::assertNull($failure);
            self::assertSame($lists ? ['select', 'update'] : ['update'], array_column($case->sql, 0));
        }
        $expected = $effect === 'stable' ? 8 : 7;
        self::assertSame([$expected, 8, 9], array_column($this->peer->select('SELECT user_id FROM cache_projects ORDER BY id'), 'user_id'));
        self::assertSame($expected, $case->reader()->project(41)->userId);
        self::assertSame(9, $case->reader()->project(43)->userId);
        if ($lists) {
            $case->assertListsEvicted($effect === 'stable' ? [7, 8] : []);
        }
        $case->assertNoReplay();
    }

    public function testTheFirstLookupCannotRedirectTheSecondGraphIdentity(): void
    {
        $case = $this->publication();
        $case->warm();
        $second = CachePublication::project(42, 7, 'changed');
        $this->db->setLogger(static function (string $kind, string $sql, ?array $params) use ($second): void {
            if ($kind === 'select' && $params === ['id' => 41]) {
                $second->id = 43;
            }
        });
        $failure = null;
        try {
            $case->writer->updateGraph(CachePublication::user(7, CachePublication::project(41, 8, 'first'), $second));
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        self::assertNotNull($failure);
        self::assertStringContainsString('key changed', $failure->getMessage());
        self::assertSame(7, $this->peer->select('SELECT user_id FROM cache_projects WHERE id = 41')[0]['user_id']);
        self::assertSame(9, $this->peer->select('SELECT user_id FROM cache_projects WHERE id = 43')[0]['user_id']);
        $case->assertListsEvicted([]);
        $case->assertCommittedRows();
    }

    public function testOwnerChangingBetweenKeyPreparationAndBindingStopsTheWholeBatch(): void
    {
        $case = $this->publication();
        $case->warm();
        $stamp = $case->revision();
        $changing = new class {
            public int $id = 42;
            public string $name = 'unstable';
            private int $reads = 0;
            public int $userId { get => ++$this->reads === 1 ? 7 : 10; }
        };
        $failure = null;
        try {
            $case->writer->moveProjects([CachePublication::project(41, 8, 'first'), $changing]);
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        $case->assertCommittedRows();
        self::assertNotNull($failure);
        self::assertStringContainsString('key changed', $failure->getMessage());
        self::assertSame(['select', 'select'], array_column($case->sql, 0));
        self::assertSame($stamp, $case->revision());
        self::assertSame(0, $case->log->summary()['regionEvictions']);
        $case->assertListsEvicted([]);
    }

    public function testOpeningATransactionWhileBindingCannotPublishBeforeCommit(): void
    {
        $case = $this->publication();
        $case->warm();
        $stamp = $case->revision();
        $tx = $this->db->getTransactionManager();
        $item = new class($tx) {
            public int $id = 41;
            public int $userId = 8;
            public function __construct(private TransactionExecutor $tx) {}
            public string $name {
                get {
                    $this->tx->beginTransaction();
                    return 'changed';
                }
            }
        };
        $failure = null;
        try {
            $case->writer->moveProjects([$item]);
        } catch (\LogicException $error) {
            $failure = $error;
        }
        self::assertSame(1, $tx->getLevel());
        $case->assertListsEvicted([]);
        self::assertNotNull($failure);
        self::assertStringContainsString('transaction level', $failure->getMessage());
        self::assertSame(['select'], array_column($case->sql, 0));
        self::assertTrue($tx->commit());
        self::assertSame($stamp, $case->revision());
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public function testDataAccessCanBindTheSameCommandWithoutPreparedMapperKeys(): void
    {
        $mapping = (new MappingCompiler())->compileFile(CachePublication::FIXTURE);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $dataAccess = $mapping->symbols->dataAccess;
        $access = new $dataAccess(CachePublication::clients($this->db));
        $result = $access->moveProjects((static function () {
            yield 3 => CachePublication::project(41, 8, 'first');
            yield 3 => CachePublication::project(42, null, 'second');
        })());
        self::assertSame(2, $result['rowCount']);
        self::assertSame([8, null, 9], array_column($this->peer->select('SELECT user_id FROM cache_projects ORDER BY id'), 'user_id'));
    }

    public function testManagedBulkReadsOnlyActiveBindingsInAutomaticAndFixedSql(): void
    {
        $compiler = new MappingCompiler();
        foreach ([null, SqlDialect::Sqlite] as $dialect) {
            $xml = strtr(file_get_contents(CachePublication::FIXTURE), [
                'classPrefix="CacheWrites"' => $dialect === null ? 'classPrefix="AutoMoves"' : 'classPrefix="FixedMoves"',
                'WHERE id = #{items.id}' => 'WHERE id = #{items.id} --2 + #{items.unused}',
            ]);
            if ($dialect === null) {
                try {
                    $compiler->compileXml($xml);
                    self::fail('An ambiguous predicate cannot establish the previous owner.');
                } catch (MappingException $error) {
                    self::assertStringContainsString('cannot prove deterministic invalidation', $error->getMessage());
                }
            }
            // Keep the keyed graph and its progress tracking, without a cached collection.
            $xml = str_replace('cacheUsage="read_write" cacheRegion="projects.lists"', '', $xml);
            $draft = (new MapperXmlParser())->parseDraft($xml, dialect: $dialect);
            self::assertSame('items', $compiler->validateDraft($draft)->getStatement('moveProjects')->write->bulkParam);
            $mapping = $compiler->compileDraft($draft);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $case = $this->publication($mapping->symbols->registry);
            $case->assertCommittedRows();
            $project = CachePublication::project(41, $dialect === null ? 8 : 7, 'same');
            self::assertSame(1, $case->writer->moveProjects([$project]));
            self::assertSame(['update'], array_column($case->sql, 0));
            self::assertSame(['items__userId', 'items__name', 'items__id'], array_keys($case->sql[0][2]));
            self::assertSame(1, $case->log->regionSummary(CachePublication::ENTITY)['regionEvictions']);
            $case->assertCommittedRows();
        }
    }

    public function testVariadicInputCanShareANameWithTheProgressVariable(): void
    {
        $registry = CachePublication::registry('VariadicWrites', [
            CacheWrites::class => VariadicCacheWrites::class,
            'items' => '__written',
        ]);
        $case = $this->publication($registry);
        $case->warm();
        self::assertSame(2, $case->writer->moveProjects(
            CachePublication::project(41, 8, 'moved'), CachePublication::project(42, 7, 'returned'),
        ));
        $case->assertListsEvicted([7, 8]);
        $case->assertCommittedRows();
    }

    public static function writeBoundaries(): iterable
    {
        foreach (['direct insert', 'direct partial', 'direct delete', 'insert', 'partial', 'orphan', 'by owner'] as $op) {
            foreach (['commit', 'rollback', 'rollback savepoint', 'release savepoint + rollback', 'release savepoint + commit'] as $finish) {
                yield "{$op} {$finish}" => [$op, $finish, true];
            }
            yield "nonstrict {$op}" => [$op, 'commit', false];
        }
    }

    /** @dataProvider writeBoundaries */
    public function testPublicationBoundary(string $operation, string $finish, bool $strict): void
    {
        $registry = $strict ? CachePublication::registry() : CachePublication::registry('NonstrictWrites', [
            'cacheUsage="read_write"' => 'cacheUsage="nonstrict_read_write"',
        ]);
        $case = $this->publication($registry);
        $case->checkBoundary($operation, $finish, $strict);
    }

    private const array SHARED_ID = [
        '<id property="id" column="user_id"/>' => '<id property="id" column="id"/>',
        'column="{userId=user_id}"' => 'column="{userId=id}"',
        'SELECT id AS user_id FROM cache_users' => 'SELECT id FROM cache_users',
    ];

    public static function sharedIdWrites(): iterable
    {
        foreach (['insert', 'direct partial', 'partial', 'by owner', 'direct success', 'graph success', 'direct batch', 'graph batch'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /** @dataProvider sharedIdWrites */
    public function testOwnerIdIsNotTheChildColumnInTheLoaderPredicate(string $operation): void
    {
        $registry = CachePublication::registry('SharedIdWrites', self::SHARED_ID);
        $this->publication($registry)->check($operation, 'commit');
    }

    public function testLookupAliasIsSeparateFromThePhysicalOwnerColumn(): void
    {
        $registry = CachePublication::registry('ChildOwnerAlias', self::SHARED_ID + [
            'property="userId" column="user_id"' => 'property="userId" column="child_owner"',
            'SELECT id, user_id, name' => 'SELECT id, user_id AS child_owner, name',
        ]);
        $this->publication($registry)->checkPartialBatch(true, 'autocommit');
    }

    public function testComplexLoaderWithOverlappingIdsNeedsAnExplicitOwnerAlias(): void
    {
        $filter = [
            'keyComparison="exactInteger"' => '',
            '#{userId} ORDER BY id' => '#{userId} AND name IS NOT NULL ORDER BY id',
        ];
        $registry = CachePublication::registry('FilteredByExplicitAlias', $filter);
        $this->publication($registry)->checkSuccessfulBatch(false, wholeRegion: true);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches('/projects.*alias/i');
        CachePublication::registry('FilteredWithSharedId', self::SHARED_ID + $filter);
    }

    public function testSuccessDeduplicatesOnlyChangedPositionsAndConsumesInputOnce(): void
    {
        $registry = CachePublication::registry('FilteredMoves', [
            'WHERE id = #{items.id}' => 'WHERE id = #{items.id} AND user_id &lt;> 9',
        ]);
        $case = $this->publication($registry);
        $case->warm();
        $stamp = $case->revision();
        $items = (static function () {
            yield 5 => CachePublication::project(41, 8, 'moved');
            yield 5 => CachePublication::project(43, 10, 'skipped');
            yield 1 => CachePublication::project(42, null, 'unlinked');
        })();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(2, $case->writer->moveProjects($items));
        self::assertFalse($items->valid());
        self::assertSame(['select', 'select', 'select', 'update', 'update', 'update'], array_column($case->sql, 0));
        self::assertSame([41, 43, 42], array_column(array_column(array_slice($case->sql, 0, 3), 2), 'id'));
        $dml = array_slice($case->sql, 3);
        self::assertSame([
            'UPDATE cache_projects SET user_id = :items__userId, name = :items__name WHERE id = :items__id AND user_id <> 9',
        ], array_unique(array_column($dml, 1)));
        self::assertSame([
            ['items__userId' => 8, 'items__name' => 'moved', 'items__id' => 41],
            ['items__userId' => 10, 'items__name' => 'skipped', 'items__id' => 43],
            ['items__userId' => null, 'items__name' => 'unlinked', 'items__id' => 42],
        ], array_column($dml, 2));
        $case->assertPending();
        self::assertTrue($tx->commit());
        self::assertNotSame($stamp, $case->revision());
        self::assertSame(2, $case->log->regionSummary(CachePublication::LISTS)['evictions']);
        self::assertSame(1, $case->log->regionSummary(CachePublication::QUERY)['regionEvictions']);
        $case->assertListsEvicted([7, 8]);
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public static function batchPaths(): iterable
    {
        yield 'direct' => [false];
        yield 'graph' => [true];
    }

    /** @dataProvider batchPaths */
    public function testMissingLastRowStopsAllDmlAndEvictions(bool $graph): void
    {
        $case = $this->publication();
        $case->checkMissingBatch($graph);
    }

    /** @dataProvider batchPaths */
    public function testSuccessfulTransferDeduplicatesSharedOwners(bool $graph): void
    {
        $case = $this->publication();
        $case->checkSuccessfulBatch($graph);
    }

    public function testAllZeroRowsCancelThePreparedEntityAndListActionsButNotTheQueryReservation(): void
    {
        $registry = CachePublication::registry('NoMoves', [
            'WHERE id = #{items.id}' => 'WHERE id = #{items.id} AND user_id IS NULL',
        ]);
        $case = $this->publication($registry);
        $case->warm();
        $stamp = $case->revision();
        $managed = $case->writer->project(41);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(0, $case->writer->moveProjects([CachePublication::project(41, 8, 'changed')]));
        $case->assertPending();
        self::assertTrue($tx->commit());
        self::assertSame($managed, $case->writer->project(41));
        self::assertSame(0, $case->log->regionSummary(CachePublication::ENTITY)['regionEvictions']);
        self::assertNotSame($stamp, $case->revision());
        $case->assertListsEvicted([]);
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public function testLostReplyKeepsTheOriginalErrorAndExcludesUnsentItems(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn($this->db->getTransactionManager());
        $client->method('select')->willReturnCallback($this->db->select(...));
        $failure = new \RuntimeException('Lost reply');
        $client->method('update')->willReturnCallback(function ($sql, $bind) use ($failure): never {
            $this->db->update($sql, $bind);
            throw $failure;
        });
        $case = $this->publication(client: $client);
        $case->warm();
        try {
            $case->writer->moveProjects([CachePublication::project(41, 8, 'moved'), CachePublication::project(43, 10, 'later')]);
            self::fail('Expected a lost reply.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['select', 'select', 'update'], array_column($case->sql, 0));
        $case->assertListsEvicted([7, 8]);
        $case->assertCommittedRows();
    }

    public function testSqlObserverCannotRedirectALaterWriteAwayFromThePreparedLists(): void
    {
        $case = $this->publication();
        $case->warm();
        $first = CachePublication::project(41, 8, 'first');
        $second = CachePublication::project(42, 7, 'second');
        $this->db->setLogger(static function (string $kind, string $sql, ?array $params) use ($first, $second): void {
            if ($kind === 'select' && $params === ['id' => 42]) {
                $first->userId = 9;
            } elseif ($kind === 'update' && $params['items__id'] === 41) {
                $second->userId = 10;
            }
        });
        self::assertSame(2, $case->writer->moveProjects([$first, $second]));
        self::assertSame(10, $second->userId);
        $case->assertListsEvicted([7, 8, 9]);
        $case->assertCommittedRows();
    }

    public function testIterableOpeningATransactionCannotForceInlinePublication(): void
    {
        $case = $this->publication();
        $case->warm();
        $stamp = $case->revision();
        $tx = $this->db->getTransactionManager();
        $items = (static function () use ($tx) {
            $tx->beginTransaction();
            yield CachePublication::project(41, 8, 'changed');
        })();
        self::assertSame(1, $case->writer->moveProjects($items));
        $case->assertPending();
        self::assertTrue($tx->rollBack());
        self::assertSame($stamp, $case->revision());
        $case->assertListsEvicted([]);
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public static function listCaching(): iterable
    {
        yield 'with collection keys' => [true];
        yield 'entity only' => [false];
    }

    /** @dataProvider listCaching */
    public function testBatchUsesTheSavepointActiveAfterReadingItsInput(bool $lists): void
    {
        $registry = $lists ? CachePublication::registry() : CachePublication::registry('EntityMoves', [
            'cacheUsage="read_write" cacheRegion="projects.lists"' => '',
        ]);
        $case = $this->publication($registry);
        $case->assertCommittedRows();
        $stamp = $case->revision();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $items = (static function () use ($tx) {
            $tx->beginTransaction();
            yield CachePublication::project(41, 8, 'changed');
        })();
        self::assertSame(1, $case->writer->moveProjects($items));
        self::assertSame(8, $case->writer->project(41)->userId);
        self::assertTrue($tx->rollBack());
        self::assertSame(7, $case->writer->project(41)->userId);
        self::assertTrue($tx->commit());
        self::assertSame($stamp, $case->revision());
        self::assertSame(0, $case->log->regionSummary(CachePublication::ENTITY)['regionEvictions']);
        if ($lists) {
            $case->assertListsEvicted([]);
        }
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }

    public static function closedScopes(): iterable
    {
        foreach (['direct', 'graph'] as $path) {
            yield "{$path} commit" => [$path, true, false];
            yield "{$path} rollback" => [$path, false, false];
            yield "{$path} replace after commit" => [$path, true, true];
            yield "{$path} replace after rollback" => [$path, false, true];
        }
    }

    /** @dataProvider closedScopes */
    public function testAbortedWriteCannotLeaveEvictionsInAnotherTransaction(string $path, bool $commit, bool $replace): void
    {
        $case = $this->publication();
        $case->warm();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->setLogger(static function (string $kind) use ($tx, $commit, $replace): void {
            if ($kind !== 'update') {
                return;
            }
            $commit ? $tx->commit() : $tx->rollBack();
            if ($replace) {
                $tx->beginTransaction();
            }
        });
        try {
            $project = CachePublication::project(41, 8, 'moved');
            if ($path === 'direct') {
                $case->writer->moveProjects([$project]);
            } else {
                $case->writer->updateGraph(CachePublication::user(7, $project));
            }
            self::fail('Changing the scope while executing SQL must interrupt the batch.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame((int)$replace, $tx->getLevel());
        if ($replace) {
            self::assertTrue($tx->rollBack());
        }
        $case->assertNoReplay();
        $metric = $path === 'direct' ? 'regionEvictions' : 'evictions';
        self::assertSame((int)$commit, $case->log->regionSummary(CachePublication::ENTITY)[$metric]);
        $case->assertListsEvicted($commit ? [7, 8] : []);
        $case->assertCommittedRows();
    }

    public static function partialBatches(): iterable
    {
        foreach (['autocommit', 'rollback', 'commit', 'rollback savepoint', 'release savepoint + rollback'] as $finish) {
            yield "direct {$finish}" => [false, $finish];
            yield "graph {$finish}" => [true, $finish];
        }
    }

    /** @dataProvider partialBatches */
    public function testBulkFailureAfterOneSuccessfulUpdate(bool $graph, string $finish): void
    {
        $case = $this->publication();
        $case->checkPartialBatch($graph, $finish);
    }

    public static function conflicts(): iterable
    {
        foreach (['direct', 'graph', 'persistAll'] as $path) {
            foreach (['new', 'skip', 'move', 'error'] as $effect) {
                foreach (['commit', 'rollback savepoint', 'release savepoint + rollback'] as $finish) {
                    yield "{$path} {$effect} {$finish}" => [$path, $effect, $finish];
                }
            }
        }
    }

    /** @dataProvider conflicts */
    public function testMappedUpsertKeepsQueryReservationSeparateFromL2(string $path, string $effect, string $finish): void
    {
        $move = $effect === 'move';
        $update = $move ? ' upsertUpdate="user_id,name"' : '';
        $registry = CachePublication::registry($move ? 'MoveOnConflict' : 'KeepOnConflict', [
            '<insert id="insertProject">' => '<insert id="insertProject" upsert="pg" upsertConflict="id"' . $update . '>',
        ]);
        $case = $this->publication($registry);
        $case->warm();
        $stamp = $case->revision();
        $old = $case->writer->project(41);
        $snapshot = $case->context->snapshotMap->get(Project::class, '41');
        $id = $move || $effect === 'skip' ? 41 : 44;
        $project = CachePublication::project($id, 8, $effect === 'error' ? 'three' : 'proposed');
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        try {
            if ($path === 'direct') {
                $case->writer->insertProject($project);
            } elseif ($path === 'persistAll') {
                $case->work->persistAll(
                    [$project], static fn(array $batch) => $case->writer->insertGraph($batch[0]),
                    bulkThreshold: 1, flushOptions: FlushOptions::joinExisting(),
                );
            } else {
                $case->work->add($project);
                $case->work->flush(FlushOptions::joinExisting());
            }
            self::assertNotSame('error', $effect);
        } catch (\PDOException $error) {
            self::assertSame('error', $effect);
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame(['insert'], array_column($case->sql, 0));
        self::assertSame($move ? null : $old, $case->context->identityMap->get(Project::class, '41'));
        self::assertSame($move ? null : $snapshot, $case->context->snapshotMap->get(Project::class, '41'));
        self::assertNull($case->context->snapshotMap->get(Project::class, '44'));
        $changed = $move || $effect === 'new';
        self::assertSame($changed ? 8 : ($id === 41 ? 7 : null), $case->writer->project($id)?->userId);
        $case->assertPending();
        self::assertTrue($finish === 'rollback savepoint' ? $tx->rollBack() : $tx->commit());
        self::assertSame(0, $case->log->summary()['puts']);
        self::assertSame(0, $case->log->summary()['evictions']);
        self::assertSame(0, $case->log->summary()['regionEvictions']);
        self::assertTrue($finish === 'release savepoint + rollback' ? $tx->rollBack() : $tx->commit());
        $commit = $finish === 'commit';
        self::assertSame($commit, $stamp !== $case->revision());
        self::assertSame((int)$commit, $case->log->regionSummary(CachePublication::QUERY)['regionEvictions']);
        self::assertSame((int)($commit && $changed), $case->log->regionSummary(CachePublication::ENTITY)['evictions']);
        self::assertSame(0, $case->log->regionSummary(CachePublication::ENTITY)['regionEvictions']);
        self::assertSame((int)($commit && $move), $case->log->regionSummary(CachePublication::LISTS)['regionEvictions']);
        self::assertSame((int)($commit && $effect === 'new'), $case->log->regionSummary(CachePublication::LISTS)['evictions']);
        self::assertSame(0, $case->log->summary()['puts']);
        if (!$commit) {
            self::assertSame($old, $case->context->identityMap->get(Project::class, '41'));
            self::assertSame($snapshot, $case->context->snapshotMap->get(Project::class, '41'));
            self::assertNull($case->context->identityMap->get(Project::class, '44'));
        }
        $case->assertCommittedRows();
        $case->assertNoReplay();
    }
}
