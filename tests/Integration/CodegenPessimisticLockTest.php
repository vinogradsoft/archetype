<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\Sti\ExampleSti\Dog;
use Archetype\Codegen\Sti\ExampleSti\LockedAnimalRegistry;
use Archetype\Codegen\User\ExamplePessimistic\ExamplePessimisticRegistry;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\PdoClient;
use Archetype\Database\PdoTransactionExecutor;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

interface LockingClient extends Client, ProviderCapabilitiesProvider {}

final class LockedDocument
{
    public int $id;
    public string $title;
    public readonly ?string $tag;
}

interface LockedDocumentRepository
{
    public function load(int $id): LockedDocument;
}

final readonly class LockRequest
{
    public function __construct(private \Closure $read) {}

    public function getId(): int
    {
        return ($this->read)();
    }
}

final class ScopedDocument
{
    public static ?\Closure $duringLoad = null;
    public int $id;

    public function setId(int $id): void
    {
        $this->id = $id;
        if (self::$duringLoad !== null) {
            (self::$duringLoad)();
        }
    }
}

interface LockScopeRepository
{
    public function probe(LockRequest $request): array;
    public function streamIds(): iterable;
    public function streamDocuments(): iterable;
    public function ordinary(): ScopedDocument;
    public function ordinaryStream(): iterable;
    public function document(): ScopedDocument;
    public function detached(): ScopedDocument;
    public function allDetached(): array;
}

final class CodegenPessimisticLockTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $mapping = (new MappingCompiler())->compileFile($root . '/tests/fixtures/xml/examples/pessimistic-lock.xml');
        foreach ((new StubGenerator())->write($mapping, $root . '/var/generated') as $file) {
            require_once $file;
        }
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="LockScope" interface="Test\Integration\LockScopeRepository">
              <resultMap id="Document" type="Test\Integration\ScopedDocument">
                <id property="id" column="id" writeAccess="setter"/>
              </resultMap>
              <select id="ordinary" resultMap="Document">SELECT id FROM documents LIMIT 1</select>
              <select id="ordinaryStream" resultMap="Document" stream="true">SELECT id FROM documents</select>
              <select id="document" resultMap="Document" lock="update">SELECT id FROM documents LIMIT 1</select>
              <select id="detached" resultMap="Document" noIdentity="true" lock="update">
                SELECT id FROM documents LIMIT 1
              </select>
              <select id="allDetached" resultMap="Document" noIdentity="true" lock="update">
                SELECT id FROM documents ORDER BY id
              </select>
              <select id="probe" resultType="array" lock="update">
                SELECT id FROM documents WHERE id = #{request.id}
              </select>
              <select id="streamIds" resultType="int" stream="true" lock="share">
                SELECT id FROM documents ORDER BY id
              </select>
              <select id="streamDocuments" resultMap="Document" stream="true" noIdentity="true" lock="update">
                SELECT id FROM documents ORDER BY id
              </select>
            </mapper>
            XML);
        foreach ((new StubGenerator())->write($mapping, $root . '/var/generated') as $file) {
            require_once $file;
        }
    }

    private function lockScopeMapper(Client $client, TransactionExecutor $tx): LockScopeMapper
    {
        $client->method('getTransactionManager')->willReturn($tx);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        return LockScopeRegistry::create($clients);
    }

    /** @requires extension pdo_sqlite */
    public function testBindingCannotReplaceTransactionBeforeLockingSql(): void
    {
        $tx = new PdoTransactionExecutor('default', new \PDO('sqlite::memory:'));
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('select');
        $mapper = $this->lockScopeMapper($client, $tx);
        $tx->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('transaction level changed');
            $mapper->probe(new LockRequest(static function () use ($tx): int {
                $tx->rollBack();
                $tx->beginTransaction();
                return 1;
            }));
        } finally {
            $tx->rollBack();
        }
    }

    /** @requires extension pdo_sqlite */
    public function testLockingQueryCannotReturnRowsAfterAClientReplacesTheScope(): void
    {
        $tx = new PdoTransactionExecutor('default', new \PDO('sqlite::memory:'));
        $client = $this->createStub(Client::class);
        $client->method('select')->willReturnCallback(static function () use ($tx): array {
            $tx->commit();
            $tx->beginTransaction();
            return [['id' => 1]];
        });
        $mapper = $this->lockScopeMapper($client, $tx);
        $tx->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('transaction level changed');
            $mapper->probe(new LockRequest(static fn() => 1));
        } finally {
            $tx->rollBack();
        }
    }

    public static function firstLoads(): iterable
    {
        yield 'managed single read' => ['ordinary'];
        yield 'managed stream' => ['ordinaryStream'];
        yield 'managed lock' => ['document'];
        yield 'detached one' => ['detached'];
        yield 'detached list' => ['allDetached'];
        yield 'detached stream' => ['streamDocuments'];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider firstLoads
     */
    public function testAFirstLoadCannotPublishAfterTheTransactionChanges(string $method): void
    {
        $tx = new PdoTransactionExecutor('default', new \PDO('sqlite::memory:'));
        $client = $this->createStub(Client::class);
        $client->method('select')->willReturn([['id' => 1]]);
        $client->method('selectStream')->willReturn([['id' => 1]]);
        $mapper = $this->lockScopeMapper($client, $tx);
        $identities = new \Archetype\Mapper\SharedIdentityMap();
        $mapper->setIdentityMap($identities);
        $tx->beginTransaction();
        ScopedDocument::$duringLoad = static function () use ($tx): void {
            $tx->rollBack();
            $tx->beginTransaction();
        };
        try {
            $result = $mapper->{$method}();
            if ($result instanceof \Generator) {
                $result->current();
            }
            self::fail('The transaction that read the row has ended.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level changed', $error->getMessage());
            self::assertSame([], $identities->getAll());
        } finally {
            ScopedDocument::$duringLoad = null;
            $tx->rollBack();
        }
    }

    public static function lockedStreams(): iterable
    {
        yield 'scalar' => ['streamIds', [1, 2]];
        yield 'detached' => ['streamDocuments', [['id' => 1], ['id' => 2]]];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider lockedStreams
     */
    public function testLockingStreamCannotResumeInAnotherTransaction(string $method, array $rows): void
    {
        $tx = new PdoTransactionExecutor('default', new \PDO('sqlite::memory:'));
        $client = $this->createStub(Client::class);
        $client->method('selectStream')->willReturn($rows);
        $mapper = $this->lockScopeMapper($client, $tx);
        $tx->beginTransaction();
        try {
            $stream = $mapper->{$method}();
            $first = $stream->current();
            self::assertSame(1, is_int($first) ? $first : $first->id);
            $tx->commit();
            $tx->beginTransaction();
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('transaction level changed');
            $stream->next();
        } finally {
            $tx->rollBack();
        }
    }

    public static function dialects(): iterable
    {
        yield 'PostgreSQL and MySQL' => [false, 'FOR SHARE'];
        yield 'MariaDB' => [true, 'LOCK IN SHARE MODE'];
    }

    /** @dataProvider dialects */
    public function testSqlGoesToPrimaryWithOneFinalClause(bool $maria, string $share): void
    {
        $tx = $this->createStub(TransactionExecutor::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('getScopeId')->willReturn(7);
        $primary = $this->createMock(LockingClient::class);
        $primary->method('getTransactionManager')->willReturn($tx);
        $primary->method('providerCapabilities')->willReturn(
            new ProviderCapabilities(true, true, true, false, true, true, true, usesLockInShareMode: $maria)
        );
        $replica = $this->createMock(Client::class);
        $replica->expects(self::never())->method('select');
        $sent = [];
        $primary->expects(self::exactly(5))->method('select')->willReturnCallback(
            static function (string $sql, ?array $bindings = null) use (&$sent): array {
                $sent[] = [preg_replace('/\s+/', ' ', $sql), $bindings];
                return [];
            }
        );
        $clients = new ClientRegistry();
        $clients->register('primary', fn() => $primary);
        $clients->register('replica', fn() => $replica);
        $clients->registerReadWrite('default', 'primary', 'replica', 0);
        $mapper = ExamplePessimisticRegistry::create($clients);
        $mapper->getUser(1);
        $mapper->getUserNowait(2);
        $mapper->findUsers(null);
        $mapper->findUsers('active');
        $mapper->findUsersSkipLocked('pending');
        self::assertSame([
            ['SELECT id, name FROM users WHERE id = :id FOR UPDATE', ['id' => 1]],
            ['SELECT id, name FROM users WHERE id = :id FOR UPDATE NOWAIT', ['id' => 2]],
            ["SELECT id, name FROM users {$share}", null],
            ["SELECT id, name FROM users WHERE status = :status {$share}", ['status' => 'active']],
            ["SELECT id, name FROM users WHERE status = :status {$share} SKIP LOCKED", ['status' => 'pending']],
        ], $sent);
    }

    public function testNoQueryIsRoutedToAReplicaInAutocommit(): void
    {
        $tx = $this->createStub(TransactionExecutor::class);
        $tx->method('getLevel')->willReturn(0);
        $primary = $this->createMock(Client::class);
        $primary->method('getTransactionManager')->willReturn($tx);
        $primary->expects(self::never())->method('select');
        $replica = $this->createMock(Client::class);
        $replica->expects(self::never())->method('select');
        $clients = new ClientRegistry();
        $clients->register('primary', fn() => $primary);
        $clients->register('replica', fn() => $replica);
        $clients->registerReadWrite('default', 'primary', 'replica', 0);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');
        ExamplePessimisticRegistry::create($clients)->getUser(1);
    }

    public function testNoopTransactionCannotLockRowsEvenAtPositiveDepth(): void
    {
        $tx = new NoopTransactionExecutor('noop');
        $tx->beginTransaction();
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->expects(self::never())->method('select');
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $client);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('select findUsers');
        ExamplePessimisticRegistry::create($clients)->findUsers(null);
    }

    /** @requires extension pdo_sqlite */
    public function testLockCursorCannotYieldAfterPdoEndedTheTransactionDirectly(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $tx = new PdoTransactionExecutor('default', $pdo);
        $client = $this->createStub(Client::class);
        $client->method('selectStream')->willReturn([1, 2]);
        $mapper = $this->lockScopeMapper($client, $tx);
        $tx->beginTransaction();
        $stream = $mapper->streamIds();
        self::assertSame(1, $stream->current());
        self::assertTrue($pdo->commit());
        self::assertSame(1, $tx->getLevel());
        try {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('active transaction');
            $stream->next();
        } finally {
            self::assertFalse($tx->rollBack());
        }
    }

    public function testPdoMustStillBeInsideTheManagedTransaction(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $tx = new PdoTransactionExecutor('default', $pdo);
        self::assertTrue($tx->beginTransaction());
        $tx->addAfterRollbackCallback(static fn() => self::fail('Rollback was never confirmed.'));
        self::assertTrue($pdo->commit());
        self::assertSame(1, $tx->getLevel());
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->expects(self::never())->method('select');
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $client);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');
        try {
            ExamplePessimisticRegistry::create($clients)->getUser(1);
        } finally {
            self::assertFalse($tx->rollBack());
            self::assertSame(0, $tx->getLevel());
            self::assertTrue($tx->beginTransaction());
            self::assertTrue($tx->rollBack());
        }
    }

    public function testUnsupportedProviderRejectsBeforeSql(): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("feature 'locks' (select getUser)");
        ExamplePessimisticRegistry::create($clients)->getUser(1);
    }

    public static function collectionLoaders(): iterable
    {
        yield 'single' => ['codegen-relation-insert-batch-collection-cache.xml', 'findProjectsByUser'];
        yield 'batch' => ['codegen-post-select-collection-cache-batch.xml', 'findCommentsByPosts'];
    }

    /** @dataProvider collectionLoaders */
    public function testCollectionCacheCannotHideLockingSelect(string $file, string $method): void
    {
        $xml = file_get_contents(dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen/' . $file);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("cannot use locking select '{$method}'");
        (new MapperXmlParser())->parseString(str_replace(
            "id=\"{$method}\"", "id=\"{$method}\" lock=\"update\"", $xml
        ));
    }

    public static function invalidOptions(): iterable
    {
        yield 'unknown lock' => ['lock="other"', '', 'Unsupported lock mode'];
        yield 'missing mode' => ['lockWait="nowait"', '', 'lockWait requires lock'];
        yield 'unknown wait' => ['lock="share" lockWait="later"', '', 'Unsupported lock wait'];
        yield 'result cache' => ['lock="update" cacheTtl="60"', '', 'cacheTtl is not allowed with lock'];
        yield 'conditional lock' => ['lock="update"', '<if test="id != null">WHERE id = #{id} FOR SHARE</if>', 'SQL already contains a row lock'];
        yield 'alternative lock' => [
            'lock="share"',
            '<choose><when test="id != null">WHERE id = #{id}</when><otherwise>FOR UPDATE</otherwise></choose>',
            'SQL already contains a row lock',
        ];
        yield 'trim suffix' => ['lock="share"', '<trim suffix="FOR UPDATE">WHERE id = #{id}</trim>', 'SQL already contains a row lock'];
        yield 'filter' => ['lock="update" globalFilter="enabled = 1 FOR SHARE"', '', 'globalFilter must not contain a row lock'];
        foreach (['FOR UPDATE', 'FOR SHARE NOWAIT', 'FOR NO KEY UPDATE', 'LOCK IN SHARE MODE'] as $lock) {
            yield $lock => ['lock="update"', $lock, 'SQL already contains a row lock'];
        }
    }

    /** @dataProvider invalidOptions */
    public function testInvalidLockOptionsFailAtParseTime(string $options, string $tail, string $message): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage($message);
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Tests\InvalidLock">
  <select id="load" resultType="array" {$options}>SELECT id FROM users {$tail}</select>
</mapper>
XML);
    }

    public function testLiteralAndNestedLockAreNotAnOuterRowLock(): void
    {
        $ir = (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Tests\NestedLock">
  <select id="load" resultType="array" lock="update" lockWait="SKIP LOCKED">
    SELECT 'FOR UPDATE', id FROM users WHERE id IN (SELECT id FROM members FOR SHARE)
  </select>
</mapper>
XML);
        self::assertSame('skip_locked', $ir->getStatement('load')->getLockWait());
    }

    public function testPrimaryKeyLookupCannotBypassRowLock(): void
    {
        $xml = file_get_contents(dirname(__DIR__, 2) . '/tests/fixtures/xml/e2e/e2e-pessimistic-lock.xml');
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("lookup on select 'findForUpdate' requires static SQL without locks");
        (new MapperXmlParser())->parseString(str_replace(
            'id="findForUpdate"', 'id="findForUpdate" lookup="primaryKey"', $xml
        ));
    }

    public function testInitializedNullableReadonlyFieldIsCheckedBeforeMutableFields(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Integration" classPrefix="LockedDocument" interface="Test\Integration\LockedDocumentRepository">
  <resultMap id="Document" type="Test\Integration\LockedDocument">
    <id property="id" column="id" cast="int"/>
    <result property="title" column="title"/>
    <result property="tag" column="tag"/>
  </resultMap>
  <select id="load" resultMap="Document" lock="update">
    SELECT id, title, tag FROM documents WHERE id = #{id}
  </select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $row = ['id' => 1, 'title' => 'first', 'tag' => null];
        $mapper = LockedDocumentRegistry::create($this->clientsReturningRows(
            [$row],
            [['title' => 'second'] + $row],
            [['title' => 'third', 'tag' => 'new'] + $row],
        ));
        $document = $mapper->load(1);
        self::assertSame($document, $mapper->load(1));
        self::assertSame('second', $document->title);
        try {
            $mapper->load(1);
            self::fail('A different readonly value must prevent a partial refresh.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('readonly property', $error->getMessage());
        }
        self::assertSame('second', $document->title);
        self::assertNull($document->tag);
    }

    public function testChangedDiscriminatorCannotCorruptManagedInstance(): void
    {
        $xml = file_get_contents(dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen/codegen-sti.xml');
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            ['<mapper ', '<select id="getAnimal"'],
            ['<mapper classPrefix="LockedAnimal" ', '<select lock="update" id="getAnimal"'],
            $xml
        ));
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $dog = ['id' => 1, 'type' => 'dog', 'name' => 'Rex', 'barks' => true, 'lives' => null];
        $mapper = LockedAnimalRegistry::create($this->clientsReturningRows(
            [$dog],
            [['barks' => false] + $dog],
            [['name' => 'Max', 'type' => 'cat', 'lives' => 9] + $dog],
        ));
        $animal = $mapper->getAnimals()[0];
        self::assertInstanceOf(Dog::class, $animal);
        self::assertSame($animal, $mapper->getAnimal(1));
        self::assertFalse(MapperHelper::readKey($animal, 'barks'));
        try {
            $mapper->getAnimal(1);
            self::fail('A changed discriminator requires a new managed instance.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('discriminator', $error->getMessage());
        }
        self::assertSame('dog', MapperHelper::readKey($animal, 'type'));
        self::assertSame('Rex', MapperHelper::readKey($animal, 'name'));
    }

    private function clientsReturningRows(array ...$rows): ClientRegistry
    {
        $tx = $this->createStub(TransactionExecutor::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('getScopeId')->willReturn(7);
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->method('select')->willReturnOnConsecutiveCalls(...$rows);
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $client);
        return $clients;
    }
}
