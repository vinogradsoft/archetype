<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExampleOptimisticFields\ExampleOptimisticFieldsRegistry;
use Archetype\Codegen\User\ExampleOptimisticFields\User;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OptimisticLockException;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class VersionedEntry
{
    public array $revisions = [];
    public int $id = 1;
    public string $name = 'old';
    public private(set) int $version = 5;
    public readonly int $fixed;

    public function recordRevision(int &$value): void
    {
        $this->revisions[] = $this->version = $value;
    }

    protected function setVersion(int $value): void
    {
        $this->version = $value;
    }
}

interface VersionedRepository
{
    public function save(VersionedEntry $entry, array $fields): void;
}

final class CodegenOptimisticLockFieldsTest extends TestCase
{
    private const string VERSIONED = <<<'XML'
        <mapper namespace="Test\Integration" classPrefix="Revisions" interface="Test\Integration\VersionedRepository">
          <resultMap id="Entry" type="Test\Integration\VersionedEntry" update="save" assign="reflection">
            <id property="id" column="id"/>
            <result property="name" column="name"/>
            <result property="version" column="version" writeAccess="setter" setter="recordRevision"/>
          </resultMap>
          <update id="save" optimisticLock="true" versionProperty="version">
            UPDATE entries
            <set>
              <if test="fields.name">name = #{entry.name},</if>
              <if test="fields.version">version = #{entry.version} + 1,</if>
            </set>
            WHERE id = #{entry.id} AND version = #{entry.version}
          </update>
        </mapper>
        XML;

    public function testVersionRequiresPublicSetterEvenWhenHydrationCanCallProtectedMethods(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('VersionedEntry::setVersion()');
        (new MappingCompiler())->compileXml(str_replace(' setter="recordRevision"', '', self::VERSIONED));
    }

    public function testVersionRequiresRepeatedWriteAccess(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('VersionedEntry::$fixed');
        (new MappingCompiler())->compileXml(str_replace(
            [' writeAccess="setter" setter="recordRevision"', 'property="version"', 'versionProperty="version"', 'entry.version', 'fields.version'],
            ['', 'property="fixed"', 'versionProperty="fixed"', 'entry.fixed', 'fields.fixed'],
            self::VERSIONED,
        ));
    }

    /** @requires extension pdo_sqlite */
    public function testDirectConflictDoesNotAcceptChangesOrBypassTheNextOptimisticCheck(): void
    {
        GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml(self::VERSIONED)));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, name TEXT, version INTEGER)');
        $db->insert("INSERT INTO entries VALUES (1, 'concurrent', 6)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $session = new SessionContext();
        $mapper = RevisionsRegistry::create($clients, $session);
        $registry = new MapperRegistry([VersionedEntry::class => $mapper], $session);
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $entry = new VersionedEntry();
        $work->attach($entry);
        $entry->name = 'new';
        $mapper->save($entry, ['name' => true, 'version' => true]);
        self::assertSame(['name' => 'old', 'version' => 5], $session->snapshotMap->get(VersionedEntry::class, '1'));
        try {
            $work->flush();
            self::fail('A direct call cannot acknowledge a stale version.');
        } catch (OptimisticLockException) {
            self::assertSame(5, $entry->version);
            self::assertSame([], $entry->revisions);
            self::assertSame(['name' => 'concurrent', 'version' => 6], $db->select('SELECT name, version FROM entries')[0]);
        }
    }

    /** @requires extension pdo_sqlite */
    public function testTheSamePlannedVersionSetterRunsOnWriteRollbackAndRetry(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::VERSIONED);
        $step = $mapping->writes->operations['Entry']->update->steps[0];
        self::assertSame('recordRevision', $step->version->setter);
        self::assertTrue($step->version->byReference);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, name TEXT, version INTEGER)');
        $db->insert("INSERT INTO entries VALUES (1, 'old', 5)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $context = new SessionContext();
        $registry = new MapperRegistry([VersionedEntry::class => RevisionsRegistry::create($clients, $context)], $context);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $entry = new VersionedEntry();
        $work->attach($entry);
        $entry->name = 'new';
        $check = static function (string $name, int $version) use ($db, $registry, $entry): void {
            $expected = ['name' => $name, 'version' => $version];
            self::assertSame($expected, $db->select('SELECT name, version FROM entries')[0]);
            self::assertSame($expected, $registry->getSnapshotMap()->get(VersionedEntry::class, '1'));
            self::assertSame($version, $entry->version);
        };
        $tx->beginTransaction();
        $work->flush();
        $check('new', 6);
        $tx->rollBack();
        $check('old', 5);
        $work->flush();
        $check('new', 6);
        self::assertSame([6, 5, 6], $entry->revisions);
    }

    /** @requires extension pdo_sqlite */
    public function testVersionAdvancesInTheSnapshotWithoutConsumingALaterEdit(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/examples/optimistic-lock-fields.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, version INTEGER)');
        $db->insert("INSERT INTO users VALUES (1, 'old', 5)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $context = new SessionContext();
        $registry = new MapperRegistry([User::class => ExampleOptimisticFieldsRegistry::create($clients, $context)], $context);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $user = new User();
        MapperHelper::assignKey($user, 'id', 1);
        MapperHelper::assignKey($user, 'name', 'old');
        MapperHelper::assignKey($user, 'version', 5);
        $work->attach($user);

        $tx->beginTransaction();
        MapperHelper::assignKey($user, 'name', 'written');
        $db->setLogger(static function () use ($db, $user): void {
            $db->setLogger(null);
            MapperHelper::assignKey($user, 'name', 'pending');
        });
        $work->flush();
        $snapshots = $registry->getSnapshotMap();
        self::assertSame(['name' => 'written', 'version' => 6], $snapshots->get(User::class, '1'));
        self::assertSame(['name' => 'written', 'version' => 6], $db->select('SELECT name, version FROM users')[0]);
        $work->flush();
        self::assertSame(['name' => 'pending', 'version' => 7], $db->select('SELECT name, version FROM users')[0]);
        $tx->rollBack();
        self::assertSame(5, MapperHelper::readKey($user, 'version'));
        self::assertSame(['name' => 'old', 'version' => 5], $snapshots->get(User::class, '1'));
        $work->flush();
        self::assertSame(['name' => 'pending', 'version' => 6], $db->select('SELECT name, version FROM users')[0]);
    }

    public function testOptimisticLockAddsVersionToFieldsUpdate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/examples/optimistic-lock-fields.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleOptimisticFields/ExampleOptimisticFieldsMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $selfBlock = $mapper->publicMethod('updateUserSelf');
        $this->assertStringContainsString("'version' => true", $selfBlock);

        $fieldsBlock = $mapper->publicMethod('updateUserFields');
        $this->assertStringContainsString("array_key_exists('version', \$fields)", $fieldsBlock);
        $this->assertStringContainsString("\$fields['version'] = true", $fieldsBlock);
        $this->assertStringContainsString('OptimisticLockException', $fieldsBlock);
    }
}
