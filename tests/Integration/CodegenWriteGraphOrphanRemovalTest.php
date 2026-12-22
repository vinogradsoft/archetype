<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Relations\ExampleOrphanRemovalBatch as Batch;
use Archetype\Codegen\Relations\ExampleOrphanRemovalByOwner as ByOwner;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenWriteGraphOrphanRemovalTest extends TestCase
{
    public static function deletions(): iterable
    {
        yield 'batch' => ['batch', Batch\ExampleOrphanRemovalBatchRegistry::class, Batch\User::class, Batch\Project::class];
        yield 'owner' => ['by-owner', ByOwner\ExampleOrphanRemovalByOwnerRegistry::class, ByOwner\User::class, ByOwner\Project::class];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider deletions
     */
    public function testOrphanDeletionEvictsStaleChildrenAndRollsBack(
        string $mode,
        string $factory,
        string $ownerType,
        string $childType
    ): void {
        $path = ProjectRoot::path("tests/fixtures/xml/write-graph/write-graph-orphan-removal-{$mode}.xml");
        $mapping = (new MappingCompiler())->compileFile($path);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $db->insert('INSERT INTO projects VALUES (3, 1), (4, 2)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $context = new SessionContext();
        $registry = new MapperRegistry([$ownerType => $factory::create($clients, $context)], $context);
        $mapper = $registry->getMapper($ownerType);
        $owner = new $ownerType();
        $child = new $childType();
        $other = new $childType();
        foreach ([1 => $owner, 3 => $child, 4 => $other] as $id => $entity) {
            MapperHelper::assignKey($entity, 'id', $id);
            $mapper->attach($entity);
        }
        $identity = $registry->getIdentityMap();
        $snapshots = $registry->getSnapshotMap();
        $snapshot = $snapshots->get($childType, '3');
        self::assertNotNull($snapshot);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $tx->beginTransaction();
        if ($mode === 'batch') {
            $work->removeOrphans($owner, 'projects', [$child]);
        } else {
            $work->removeOrphansByOwner($owner, 'projects');
        }
        $work->flush();
        self::assertSame([4], array_column($db->select('SELECT id FROM projects'), 'id'));
        self::assertNull($identity->get($childType, '3'));
        self::assertNull($snapshots->get($childType, '3'));
        self::assertSame($owner, $identity->get($ownerType, '1'));
        self::assertSame($mode === 'batch' ? $other : null, $identity->get($childType, '4'));
        $tx->rollBack();
        self::assertSame($child, $identity->get($childType, '3'));
        self::assertSame($snapshot, $snapshots->get($childType, '3'));
        self::assertSame($other, $identity->get($childType, '4'));
    }

    public function testOrphanRemovalMethodIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-orphan-removal.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleOrphanRemoval/ExampleOrphanRemovalMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $orphanBlock = $mapper->publicMethod('deleteUserProjectsOrphans');
        $this->assertStringContainsString('foreach ($items as $item)', $orphanBlock);
        $this->assertStringContainsString('$this->deleteProjectGraph($item);', $orphanBlock);
    }
}
