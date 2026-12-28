<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\Project;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\User;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\Assert;

/** Compare a fresh session on a second connection with the committed rows on that connection. */
final class CachePublication
{
    public const string RELATION = User::class . '::projects';
    public const string LISTS = 'projects.lists';
    public const string ENTITY = 'projects.entity';
    public const string QUERY = 'projects.owner';
    public const string FIXTURE = 'tests/fixtures/xml/examples/cache-writes.xml';

    public readonly StatisticsCacheLogger $log;
    public readonly object $writer;
    public readonly SessionContext $context;
    public readonly UnitOfWork $work;
    public array $sql = [];

    public function __construct(
        public readonly PdoClient $db,
        public readonly PdoClient $peer,
        public readonly L2CacheFactory $read,
        L2CacheFactory $write,
        private readonly string $registry,
        ?Client $client = null,
    ) {
        $client ??= $db;
        $this->context = new SessionContext();
        $this->log = new StatisticsCacheLogger();
        $this->writer = $registry::create(self::clients($client), $this->context, $write, $this->log);
        $this->work = new UnitOfWork(
            new MapperRegistry([Project::class => $this->writer, User::class => $this->writer], $this->context),
            $client->getTransactionManager(),
        );
        $db->setLogger(function (string $kind, string $sql, ?array $bindings): void {
            $this->sql[] = [$kind, $sql, $bindings];
        });
    }

    public static function registry(string $name = 'CacheWrites', array $changes = []): string
    {
        $xml = file_get_contents(ProjectRoot::path(self::FIXTURE));
        $xml = strtr($xml, ['classPrefix="CacheWrites"' => 'classPrefix="' . $name . '"'] + $changes);
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry;
    }

    public static function clients(Client $db): ClientRegistry
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return $clients;
    }

    public static function seed(PdoClient $db): void
    {
        $db->update('CREATE TABLE cache_users (id INT PRIMARY KEY)');
        $db->update('CREATE TABLE cache_projects (id INT PRIMARY KEY, user_id INT, name VARCHAR(40) NOT NULL UNIQUE)');
        $db->insert('INSERT INTO cache_users VALUES (7), (8), (9), (10)');
        $db->insert("INSERT INTO cache_projects VALUES (41, 7, 'one'), (42, 8, 'two'), (43, 9, 'three')");
    }

    public static function project(int $id, ?int $owner, string $name): Project
    {
        $project = new Project();
        $project->id = $id;
        $project->userId = $owner;
        $project->name = $name;
        return $project;
    }

    public static function user(int $id, Project ...$projects): User
    {
        $user = new User();
        $user->id = $id;
        $user->projects = $projects;
        return $user;
    }

    public function reader(): object
    {
        return $this->registry::create(self::clients($this->peer), new SessionContext(), $this->read);
    }

    public function assertCommittedRows(): void
    {
        $rows = $this->peer->select('SELECT id, user_id, name FROM cache_projects ORDER BY id');
        // A collection miss may repopulate entity entries. Inspect the entities first.
        $byId = array_column($rows, null, 'id');
        $reader = $this->reader();
        foreach (array_unique([41, 42, 43, 44, ...array_keys($byId)]) as $id) {
            $project = $reader->project($id);
            Assert::assertSame($byId[$id]['user_id'] ?? null, $project?->userId, "Entity owner for {$id}");
            Assert::assertSame($byId[$id]['name'] ?? null, $project?->name, "Entity name for {$id}");
            Assert::assertSame($byId[$id]['user_id'] ?? null, $reader->owner($id), "Query cache for {$id}");
        }
        $owners = $this->peer->select('SELECT id FROM cache_users ORDER BY id');
        $expected = array_fill_keys(array_column($owners, 'id'), []);
        foreach ($rows as $row) {
            if ($row['user_id'] !== null) {
                $expected[$row['user_id']][] = [$row['id'], $row['user_id'], $row['name']];
            }
        }
        $actual = [];
        foreach ($this->reader()->users() as $user) {
            $actual[$user->id] = array_map(static fn(Project $p) => [$p->id, $p->userId, $p->name], $user->projects);
        }
        Assert::assertSame($expected, $actual, 'Collection membership');
    }

    public function warm(): void
    {
        $this->assertCommittedRows();
        $this->assertListsEvicted([]);
        Assert::assertTrue($this->reader()->containsEntity(Project::class, 41));
    }

    /** @param list<int> $owners */
    public function assertListsEvicted(array $owners): void
    {
        $reader = $this->reader();
        foreach ([7, 8, 9, 10] as $id) {
            Assert::assertSame(!in_array($id, $owners, true), $reader->containsCollection(self::RELATION, ['userId' => $id]));
        }
        Assert::assertSame(count($owners), $this->log->regionSummary(self::LISTS)['evictions']);
        Assert::assertSame(0, $this->log->regionSummary(self::LISTS)['regionEvictions']);
    }

    public function revision(): string
    {
        $stamp = $this->read->getQueryRevisions()->current(self::QUERY);
        Assert::assertNotNull($stamp);
        return $stamp;
    }

    public function assertPending(): void
    {
        Assert::assertSame(0, $this->log->summary()['evictions']);
        Assert::assertSame(0, $this->log->summary()['regionEvictions']);
        Assert::assertSame(0, $this->log->summary()['puts']);
        Assert::assertNull($this->read->getQueryRevisions()->current(self::QUERY));
        $this->assertCommittedRows();
    }

    public function assertNoReplay(): void
    {
        $events = $this->log->allRegionSummaries();
        $revision = $this->revision();
        $sql = $this->sql;
        $tx = $this->db->getTransactionManager();
        Assert::assertTrue($tx->beginTransaction());
        Assert::assertTrue($tx->commit());
        Assert::assertSame($events, $this->log->allRegionSummaries());
        Assert::assertSame($revision, $this->revision());
        Assert::assertSame($sql, $this->sql);
    }

    public static function scenarios(bool $partialCommit = true): iterable
    {
        yield ['insert', 'commit'];
        yield ['partial', 'release savepoint + commit'];
        yield ['orphan', 'rollback savepoint'];
        yield ['by owner', 'release savepoint + rollback'];
        yield ['direct partial', 'commit'];
        foreach (['direct', 'graph'] as $path) {
            yield ["{$path} missing", 'autocommit'];
            yield ["{$path} success", 'commit'];
            yield ["{$path} batch", 'autocommit'];
            yield ["{$path} batch", 'rollback'];
            yield ["{$path} batch", 'rollback savepoint'];
            if ($partialCommit) {
                yield ["{$path} batch", 'commit'];
                yield ["{$path} batch", 'release savepoint + rollback'];
            }
        }
    }

    public function check(string $operation, string $finish): void
    {
        $graph = str_starts_with($operation, 'graph');
        match (true) {
            str_ends_with($operation, 'batch') => $this->checkPartialBatch($graph, $finish),
            str_ends_with($operation, 'missing') => $this->checkMissingBatch($graph),
            str_ends_with($operation, 'success') => $this->checkSuccessfulBatch($graph),
            default => $this->checkBoundary($operation, $finish),
        };
    }

    /** Check the observer registered before the DML as well as a fresh session after completion. */
    public function checkBoundary(string $operation, string $finish, bool $strict = true): void
    {
        $this->warm();
        $stamp = $this->revision();
        $insert = str_contains($operation, 'insert');
        $move = str_contains($operation, 'partial');
        $direct = str_starts_with($operation, 'direct');
        $id = $insert ? 44 : 41;
        $entity = $insert ? self::project(44, 7, 'new') : $this->writer->project(41);
        $snapshots = $this->context->snapshotMap;
        $previous = $snapshots->get(Project::class, (string)$id);
        $tx = $this->db->getTransactionManager();
        Assert::assertInstanceOf(TransactionHookExecutor::class, $tx);
        $tx->beginTransaction();
        $observed = null;
        $tx->addAfterCommitCallback(function () use (&$observed, $id): void {
            $observed = [$this->reader()->project($id)?->userId, $this->revision(), $this->log->summary()];
        });
        $nested = str_contains($finish, 'savepoint');
        if ($nested) {
            $tx->beginTransaction();
        }
        if ($move) {
            $entity->userId = 8;
        }
        if ($direct) {
            match ($operation) {
                'direct insert' => $this->writer->insertProject($entity),
                'direct partial' => $this->writer->updateProject($entity, ['userId' => true]),
                'direct delete' => $this->writer->deleteProject($id),
            };
        } else {
            match ($operation) {
                'insert' => $this->work->add($entity),
                'partial' => $this->work->markDirty($entity, ['userId' => true]),
                'orphan' => $this->work->removeOrphans(self::user(7), 'projects', [$entity]),
                'by owner' => $this->work->removeOrphansByOwner(self::user(7), 'projects'),
            };
            $this->work->flush(FlushOptions::joinExisting());
        }
        $old = $insert ? null : 7;
        $expected = $insert ? 7 : ($move ? 8 : null);
        $query = "SELECT user_id FROM cache_projects WHERE id = {$id}";
        Assert::assertSame($expected, $this->db->select($query)[0]['user_id'] ?? null);
        Assert::assertSame($old, $this->peer->select($query)[0]['user_id'] ?? null);
        $this->assertPending();
        Assert::assertSame($expected, $this->writer->project($id)?->userId);
        if ($nested) {
            if ($finish === 'rollback savepoint') {
                Assert::assertTrue($tx->rollBack());
                Assert::assertSame($stamp, $this->revision());
            } else {
                Assert::assertTrue($tx->commit());
                $this->assertPending();
            }
            Assert::assertNull($observed);
        }
        $commit = $finish === 'commit' || $finish === 'release savepoint + commit';
        $outerCommit = $commit || $finish === 'rollback savepoint';
        Assert::assertTrue($outerCommit ? $tx->commit() : $tx->rollBack());
        $final = $commit ? $expected : $old;
        Assert::assertSame($final, $this->peer->select($query)[0]['user_id'] ?? null);
        Assert::assertSame($outerCommit ? [$final, $this->revision(), $this->log->summary()] : null, $observed);
        Assert::assertSame(!$commit, $stamp === $this->revision());
        Assert::assertSame((int)$commit, $this->log->regionSummary(self::QUERY)['regionEvictions']);
        Assert::assertSame($commit ? ($move ? 2 : 1) : 0, $this->log->regionSummary(self::LISTS)['evictions']);
        $entityEvents = $this->log->regionSummary(self::ENTITY);
        $refresh = $commit && $strict && !$direct && ($insert || $move);
        Assert::assertSame((int)$refresh, $entityEvents['puts']);
        Assert::assertSame((int)($commit && !$refresh), $entityEvents['evictions'] + $entityEvents['regionEvictions']);
        if (!$commit) {
            // Direct DELETE clears the identity type. The collection's earlier
            // removal still journals and restores its own owner snapshot.
            Assert::assertSame($previous, $snapshots->get(Project::class, (string)$id));
            $managed = $insert || $operation === 'direct delete' ? null : $entity;
            Assert::assertSame($managed, $this->context->identityMap->get(Project::class, (string)$id));
        }
        $this->assertCommittedRows();
        $this->assertNoReplay();
    }

    /** @param list<Project> $items */
    private function move(bool $graph, array $items): void
    {
        if ($graph) {
            $this->work->persist(self::user(7, ...$items));
            $this->work->flush(FlushOptions::withoutTransaction());
        } else {
            $moved = $this->writer->moveProjects((static function () use ($items) { yield from $items; })());
            Assert::assertSame(count($items), $moved);
        }
    }

    public function checkMissingBatch(bool $graph): void
    {
        $this->warm();
        $stamp = $this->revision();
        $managed = $this->writer->project(41);
        $snapshot = $this->context->snapshotMap->get(Project::class, '41');
        try {
            $this->move($graph, [self::project(41, null, 'unlinked'), self::project(44, 7, 'missing')]);
            Assert::fail('A missing row cannot establish the previous owner.');
        } catch (\UnexpectedValueException $error) {
            Assert::assertStringContainsString('no row', $error->getMessage());
        }
        Assert::assertSame(['select', 'select'], array_column($this->sql, 0));
        Assert::assertSame($managed, $this->writer->project(41));
        Assert::assertSame($snapshot, $this->context->snapshotMap->get(Project::class, '41'));
        Assert::assertSame($stamp, $this->revision());
        Assert::assertSame(0, $this->log->summary()['regionEvictions']);
        Assert::assertSame(0, $this->log->summary()['evictions']);
        $this->assertListsEvicted([]);
        $this->assertCommittedRows();
        $this->assertNoReplay();
    }

    public function checkSuccessfulBatch(bool $graph, bool $wholeRegion = false): void
    {
        $this->warm();
        $stamp = $this->revision();
        $this->writer->project(41);
        $tx = $this->db->getTransactionManager();
        Assert::assertTrue($tx->beginTransaction());
        $this->move($graph, [
            self::project(41, 8, 'moved'),
            self::project(42, 7, 'returned'),
            self::project(43, null, 'unlinked'),
        ]);
        Assert::assertSame(['select', 'select', 'select', 'update', 'update', 'update'], array_column($this->sql, 0));
        Assert::assertNull($this->context->identityMap->get(Project::class, '41'));
        Assert::assertNull($this->context->snapshotMap->get(Project::class, '41'));
        $this->assertPending();
        Assert::assertTrue($tx->commit());
        Assert::assertNotSame($stamp, $this->revision());
        Assert::assertSame(1, $this->log->regionSummary(self::QUERY)['regionEvictions']);
        $entities = $this->log->regionSummary(self::ENTITY);
        Assert::assertSame($graph ? 3 : 0, $entities['evictions']);
        Assert::assertSame($graph ? 0 : 1, $entities['regionEvictions']);
        Assert::assertSame([8, 7, null], array_column($this->peer->select('SELECT user_id FROM cache_projects ORDER BY id'), 'user_id'));
        if ($wholeRegion) {
            Assert::assertSame(1, $this->log->regionSummary(self::LISTS)['regionEvictions']);
            Assert::assertSame(0, $this->log->regionSummary(self::LISTS)['evictions']);
            foreach ([7, 8, 9, 10] as $id) {
                Assert::assertFalse($this->reader()->containsCollection(self::RELATION, ['userId' => $id]));
            }
        } else {
            $this->assertListsEvicted([7, 8, 9]);
        }
        $this->assertCommittedRows();
        $this->assertNoReplay();
    }

    public function checkPartialBatch(bool $graph, string $finish): void
    {
        $this->warm();
        $stamp = $this->revision();
        $managed = $this->writer->project(41);
        $snapshot = $this->context->snapshotMap->get(Project::class, '41');
        $tx = $this->db->getTransactionManager();
        $dialect = $this->db->providerCapabilities()->dialect;
        if ($finish !== 'autocommit') {
            $tx->beginTransaction();
            if (str_contains($finish, 'savepoint')) {
                $tx->beginTransaction();
            }
        }
        $items = [
            self::project(41, 8, 'changed'),
            self::project(42, 7, 'three'),
            self::project(43, 10, 'unreached'),
        ];
        try {
            $this->move($graph, $items);
            Assert::fail('The second name is already used by project 43.');
        } catch (\PDOException $error) {
            Assert::assertSame($dialect === SqlDialect::PgSql ? '23505' : '23000', $error->getCode());
            if ($dialect === SqlDialect::Sqlite) {
                Assert::assertStringContainsString('cache_projects.name', $error->getMessage());
            }
        }
        Assert::assertSame(['select', 'select', 'select', 'update', 'update'], array_column($this->sql, 0));
        // PostgreSQL will reject any more SQL until the failing scope rolls back.
        if ($finish === 'autocommit' || $dialect !== SqlDialect::PgSql) {
            Assert::assertSame(8, $this->db->select('SELECT user_id FROM cache_projects WHERE id = 41')[0]['user_id']);
            Assert::assertSame(8, $this->writer->project(41)->userId);
        }
        if ($finish !== 'autocommit') {
            $this->assertPending();
            if ($finish === 'rollback savepoint') {
                Assert::assertTrue($tx->rollBack());
            } elseif ($finish === 'release savepoint + rollback') {
                Assert::assertTrue($tx->commit());
                $this->assertPending();
            }
            $outerCommit = $finish === 'commit' || $finish === 'rollback savepoint';
            Assert::assertTrue($outerCommit ? $tx->commit() : $tx->rollBack());
        }
        $rollback = str_contains($finish, 'rollback');
        Assert::assertSame($rollback, $stamp === $this->revision());
        Assert::assertSame($rollback ? 0 : 1, $this->log->regionSummary(self::QUERY)['regionEvictions']);
        Assert::assertSame($rollback ? 7 : 8, $this->peer->select('SELECT user_id FROM cache_projects WHERE id = 41')[0]['user_id']);
        $this->assertListsEvicted($rollback ? [] : [7, 8]);
        if ($graph && $rollback) {
            Assert::assertSame($managed, $this->context->identityMap->get(Project::class, '41'));
            Assert::assertSame($snapshot, $this->context->snapshotMap->get(Project::class, '41'));
        }
        $this->assertCommittedRows();
        Assert::assertSame($rollback ? 7 : 8, $this->writer->project(41)->userId);
        $this->assertNoReplay();
    }
}
