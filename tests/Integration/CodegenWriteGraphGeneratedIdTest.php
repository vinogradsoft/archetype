<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExampleGeneratedId\ExampleGeneratedIdRegistry;
use Archetype\Codegen\User\ExampleGeneratedId\User;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenWriteGraphGeneratedIdTest extends TestCase
{
    private Client $db;
    private MapperRegistry $registry;
    private UnitOfWork $work;

    protected function setUp(): void
    {
        $mapping = (new MappingCompiler())->compileFile($this->rootPath('tests/fixtures/xml/write-graph/write-graph-generated-id.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $this->db = $clients->get('default');
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT UNIQUE)');
        $context = new SessionContext();
        $this->registry = new MapperRegistry([User::class => ExampleGeneratedIdRegistry::create($clients, $context)], $context);
        $this->work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
    }

    private function user(string $email): User
    {
        $user = new User();
        MapperHelper::assignKey($user, 'email', $email);
        return $user;
    }

    public function testGeneratedKeyAndSnapshotTrackDifferentStagesOfTheInsert(): void
    {
        $user = $this->user('written');
        $db = $this->db;
        self::assertInstanceOf(PdoClient::class, $db);
        $db->setLogger(static function () use ($user, $db): void {
            $db->setLogger(null);
            MapperHelper::assignKey($user, 'email', 'pending');
        });

        $this->work->persistAll([$user], flushEvery: 1);
        self::assertSame(1, MapperHelper::readKey($user, 'id'));
        self::assertSame('written', $this->registry->getSnapshotMap()->get(User::class, '1')['email']);
        self::assertSame('written', $db->select('SELECT email FROM users')[0]['email']);
        $this->work->flush();
        self::assertSame('pending', $db->select('SELECT email FROM users')[0]['email']);
    }

    public function testRetryAfterOuterRollbackCannotOverwriteAReusedId(): void
    {
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $user = $this->user('first');
        $this->work->persist($user);
        $this->work->flush();
        self::assertSame(1, MapperHelper::readKey($user, 'id'));
        $tx->rollBack();
        self::assertNull(MapperHelper::readKey($user, 'id'));

        $this->db->insert("INSERT INTO users (email) VALUES ('other')");
        $this->work->persist($user);
        $this->work->flush();
        self::assertSame(2, MapperHelper::readKey($user, 'id'));
        self::assertSame(['other', 'first'], array_column($this->db->select('SELECT email FROM users ORDER BY id'), 'email'));
    }

    public function testSavepointRollbackOnlyRevertsKeysFromThatScope(): void
    {
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $first = $this->user('first');
        $this->work->persist($first);
        $this->work->flush();
        $tx->beginTransaction();
        $second = $this->user('second');
        $this->work->persist($second);
        $this->work->flush();
        self::assertSame(2, MapperHelper::readKey($second, 'id'));
        $tx->rollBack();
        $tx->commit();
        self::assertSame(1, MapperHelper::readKey($first, 'id'));
        self::assertNull(MapperHelper::readKey($second, 'id'));
    }

    public function testDirectGraphRollbackEvictsTheTemporaryIdentity(): void
    {
        $tx = $this->db->getTransactionManager();
        $user = $this->user('direct');
        $tx->beginTransaction();
        $this->registry->getWriteMapper(User::class)->insertGraph($user);
        self::assertSame($user, $this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertSame(['email' => 'direct'], $this->registry->getSnapshotMap()->get(User::class, '1'));
        $tx->rollBack();
        self::assertNull(MapperHelper::readKey($user, 'id'));
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '1'));
        $this->work->persist($user);
        $this->work->flush();
        self::assertSame(['direct'], array_column($this->db->select('SELECT email FROM users'), 'email'));
    }

    public function testFailedBatchCanBeRetriedWithTheSameObjects(): void
    {
        $first = $this->user('duplicate');
        $second = $this->user('duplicate');
        $this->work->persist($first);
        $this->work->persist($second);
        try {
            $this->work->flush();
            self::fail('The second insert must violate the unique constraint.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertNull(MapperHelper::readKey($first, 'id'));
        self::assertSame(2, $this->work->pendingCount());
        MapperHelper::assignKey($second, 'email', 'fixed');
        $this->work->flush();
        self::assertSame(1, MapperHelper::readKey($first, 'id'));
        self::assertSame(2, MapperHelper::readKey($second, 'id'));
    }

    public function testExplicitInsertRejectsAnAlreadyGeneratedKeyBeforeWriting(): void
    {
        $user = $this->user('existing');
        MapperHelper::assignKey($user, 'id', 42);
        $this->work->add($user);
        try {
            $this->work->flush();
            self::fail('An explicit insert with a generated key must fail.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('already assigned', $error->getMessage());
        }
        self::assertSame([], $this->db->select('SELECT * FROM users'));
        self::assertSame(42, MapperHelper::readKey($user, 'id'));
    }

    public function testSkippedGraphInsertCannotCompleteWithoutAnId(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\OptionalKey" interface="Test\Integration\OptionalKeyWriter">
  <resultMap id="UserMap" type="Archetype\Codegen\User\ExampleGeneratedId\User" idStrategy="generated" insert="tryInsert">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>
  <insert id="tryInsert">INSERT INTO users (email) VALUES (#{user.email}) ON CONFLICT DO NOTHING</insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $mapper = \Test\Generated\OptionalKey\OptionalKeyRegistry::create($clients, new SessionContext());
        $user = $this->user('duplicate');
        $this->db->insert("INSERT INTO users (email) VALUES ('duplicate')");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Generated id was not assigned');
        $mapper->insertGraph($user);
    }

    public function testGeneratedIdAssignsInsertResult(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-generated-id.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleGeneratedId/ExampleGeneratedIdMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBlock = $this->extractMethodBlock($mapperCode, 'insertUserGraph');
        $this->assertStringContainsString('$__insertResult = $this->insertUser(', $insertBlock);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$entity, 'id', \$__insertResult);",
            $insertBlock
        );
        $this->assertStringContainsString('identityStore->put', $insertBlock);

        $this->assertStringContainsString('function updateUserFields', $mapperCode);
        $this->assertStringContainsString('function persistUserMissingId', $mapperCode);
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

interface OptionalKeyWriter
{
    public function tryInsert(User $user): ?int;
}
