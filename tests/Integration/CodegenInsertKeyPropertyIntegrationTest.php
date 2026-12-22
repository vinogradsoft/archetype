<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenInsertKeyPropertyIntegrationTest extends TestCase
{
    private TransactionExecutor $tx;

    private function writes(): KeyWrites
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Keys" interface="Test\Integration\KeyWrites">
  <resultMap id="TagMap" type="Test\Integration\KeyTag">
    <id property="id" column="id" cast="int"/>
    <result property="label" column="label"/>
  </resultMap>
  <insert id="save" keyProperty="result.id">
    INSERT INTO tags (label) VALUES (#{result.label})
  </insert>
  <insert id="saveReturning" keyProperty="value.id" returning="id">
    INSERT INTO tags (label) VALUES (#{value.label})
  </insert>
  <insert id="saveRow" resultMap="TagMap" returning="*" assignToParam="row">
    INSERT INTO tags (label) VALUES (upper(#{row.label}))
  </insert>
  <insert id="saveWithKey">
    INSERT INTO tags (label) VALUES (#{data.label})
    <selectKey keyProperty="data.id" resultType="int">SELECT last_insert_rowid()</selectKey>
  </insert>
  <insert id="trySave" keyProperty="tag.id">
    INSERT INTO tags (label) VALUES (#{tag.label}) ON CONFLICT DO NOTHING
  </insert>
  <insert id="requiredId">
    INSERT INTO tags (label) VALUES (#{label}) ON CONFLICT DO NOTHING
  </insert>
  <insert id="upsert" upsert="pg" upsertConflict="label" upsertUpdate="label" returning="id">
    INSERT INTO tags (label) VALUES (#{label})
  </insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $clients->get('default')->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT UNIQUE)');
        $this->tx = $clients->get('default')->getTransactionManager();
        $mapper = \Test\Generated\Keys\KeysRegistry::create($clients, new SessionContext());
        return new \Test\Generated\Keys\KeysRepository($mapper);
    }

    /** @requires extension pdo_sqlite */
    public function testGraphSnapshotIncludesValuesHydratedByReturning(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\HydratedTags" interface="Test\Integration\ReturningTagWrite">
  <resultMap id="TagMap" type="Test\Integration\KeyTag" insert="saveRow" idStrategy="generated">
    <id property="id" column="id" cast="int"/>
    <result property="label" column="label"/>
  </resultMap>
  <insert id="saveRow" resultMap="TagMap" returning="*" assignToParam="row">
    INSERT INTO tags (label) VALUES (upper(#{row.label}))
  </insert>
</mapper>
XML);
        $state = $mapping->writes->operations['TagMap']->insert->insertState;
        self::assertSame('id', $state->generatedProperty);
        self::assertTrue($state->readIdentityAfter);
        self::assertTrue($state->snapshotAfter);
        self::assertNull($state->capture);
        self::assertSame([], $state->snapshotPatch);
        self::assertNull($state->assignedProperties);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = \Test\Generated\HydratedTags\HydratedTagsRegistry::create($clients, new SessionContext());
        $registry = new MapperRegistry([KeyTag::class => $mapper], $mapper->sessionContext());
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $tag = new KeyTag();
        $work->add($tag);
        $work->flush();
        self::assertSame(1, $tag->id);
        self::assertSame('TAG', $tag->label);
        self::assertSame(['id' => 1, 'label' => 'TAG'], $registry->getSnapshotMap()->get(KeyTag::class, '1'));
        $work->flush();
        self::assertSame([['label' => 'TAG']], $db->select('SELECT label FROM tags'));
    }

    /** @dataProvider keyMethods */
    public function testGeneratedKeysAreAssignedToTheOriginalArgument(string $method): void
    {
        $tag = new KeyTag();
        self::assertSame(1, $this->writes()->{$method}($tag));
        self::assertSame(1, $tag->id);
    }

    public static function keyMethods(): iterable
    {
        yield ['save'];
        yield ['saveReturning'];
        yield ['saveWithKey'];
    }

    public static function assignments(): iterable
    {
        yield from self::keyMethods();
        yield ['saveRow'];
    }

    /** @dataProvider assignments */
    public function testRollbackRestoresTheOriginalKey(string $method): void
    {
        $tag = new KeyTag();
        $tag->id = 0;
        $writes = $this->writes();
        $this->tx->beginTransaction();
        $writes->{$method}($tag);
        self::assertSame(1, $tag->id);
        $this->tx->rollBack();
        self::assertSame(0, $tag->id);
    }

    public function testRollbackRestoresAnUninitializedKey(): void
    {
        $tag = new KeyTag();
        unset($tag->id);
        $writes = $this->writes();
        $this->tx->beginTransaction();
        $writes->save($tag);
        self::assertSame(1, $tag->id);
        $this->tx->rollBack();
        self::assertFalse((new \ReflectionProperty($tag, 'id'))->isInitialized($tag));
    }

    public function testRepeatedAssignmentsUnwindToTheValueBeforeEachSavepoint(): void
    {
        $tag = new KeyTag();
        $writes = $this->writes();
        $this->tx->beginTransaction();
        $writes->save($tag);
        $this->tx->beginTransaction();
        $tag->label = 'second';
        $writes->saveReturning($tag);
        self::assertSame(2, $tag->id);
        $this->tx->rollBack();
        self::assertSame(1, $tag->id);
        $this->tx->rollBack();
        self::assertNull($tag->id);
        self::assertSame('second', $tag->label);
    }

    public function testSetterBackedKeyRollsBackThroughItsAccessors(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\SetterKeys" interface="Test\Integration\SetterWriter" assign="setter">
  <insert id="save" keyProperty="tag.id">INSERT INTO tags DEFAULT VALUES</insert>
</mapper>
XML);
        $output = (new StubGenerator())->generate($mapping);
        $source = new GeneratedClassSource($output->all()['Test/Generated/SetterKeys/SetterKeysMapper.php'], $mapping->symbols->mapper);
        $save = $source->publicMethod('save');
        self::assertStringContainsString('$__previousKey = $tag->getId();', $save);
        self::assertStringContainsString('addAfterRollbackCallback(static fn() => $tag->setId($__previousKey))', $save);
        GeneratedClasses::load($output);
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $clients->get('default')->update('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
        $tx = $clients->get('default')->getTransactionManager();
        $writer = \Test\Generated\SetterKeys\SetterKeysRegistry::create($clients, new SessionContext());
        $tx->beginTransaction();
        $tag = new SetterTag();
        $writer->save($tag);
        self::assertSame(1, $tag->getId());
        $tx->rollBack();
        self::assertNull($tag->getId());
    }

    /** @requires extension pdo_sqlite */
    public function testExplicitKeyAccessorsRestoreANonNullIdOnRollback(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\AliasedKeys" interface="Test\Integration\SetterWriter" assign="setter">
  <resultMap id="TagMap" type="Test\Integration\SetterTag">
    <id column="id" property="stored_id" readAccess="getter" getter="getId" writeAccess="setter" setter="setId"/>
  </resultMap>
  <insert id="save" keyProperty="tag.stored_id">INSERT INTO tags DEFAULT VALUES</insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
        $writer = \Test\Generated\AliasedKeys\AliasedKeysRegistry::create($clients, new SessionContext());
        $tag = new SetterTag();
        $tag->setId(42);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(1, $writer->save($tag));
        self::assertSame(1, $tag->getId());
        $tx->rollBack();
        self::assertSame(42, $tag->getId());
    }

    public function testNullableKeyTargetIsRejectedBeforeAnInsert(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('non-null');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Generated\NullableKey" interface="Test\Integration\NullableWriter">
  <insert id="save" keyProperty="tag.id">INSERT INTO tags DEFAULT VALUES</insert>
</mapper>
XML);
    }

    public function testVoidReturningRowStillRequiresTheMappedTargetType(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('assignToParam');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Generated\WrongTarget" interface="Test\Integration\WrongTargetWriter">
  <resultMap id="Tag" type="Test\Integration\KeyTag"><id property="id" column="id"/></resultMap>
  <insert id="save" resultMap="Tag" returning="*" assignToParam="tag">INSERT INTO tags DEFAULT VALUES</insert>
</mapper>
XML);
    }

    public function testADeclaredSetterMustActuallyBeCallable(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('setId');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\InvalidSetter" interface="Test\Integration\MissingSetterWriter" assign="setter">
  <insert id="save" keyProperty="tag.id">INSERT INTO tags DEFAULT VALUES</insert>
</mapper>
XML);
    }

    public static function invalidProperties(): iterable
    {
        yield 'readonly' => ['fixed'];
        yield 'static' => ['shared'];
    }

    /** @dataProvider invalidProperties */
    public function testRejectsNonReversibleKeyPropertiesDuringCompilation(string $property): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("InvalidKeyTag::{$property} must be a mutable instance property");
        (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Generated\InvalidKey" interface="Test\Integration\InvalidKeyWriter">
  <insert id="save" keyProperty="tag.{$property}">INSERT INTO tags DEFAULT VALUES</insert>
</mapper>
XML);
    }

    public function testReturnedRowHydratesTheOriginalArgument(): void
    {
        $tag = new KeyTag();
        self::assertSame($tag, $this->writes()->saveRow(row: $tag));
        self::assertSame(1, $tag->id);
        self::assertSame('TAG', $tag->label);
    }

    public function testSkippedInsertLeavesTheNewObjectUnassigned(): void
    {
        $writes = $this->writes();
        self::assertSame(1, $writes->trySave(new KeyTag()));
        $skipped = new KeyTag();
        self::assertNull($writes->trySave($skipped));
        self::assertNull($skipped->id);
    }

    public function testSkippedInsertDoesNotFabricateARequiredId(): void
    {
        $writes = $this->writes();
        self::assertSame(1, $writes->requiredId('one'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No key returned for requiredId');
        $writes->requiredId('one');
    }

    public function testUpsertReturnsTheKeyOfTheUpdatedRow(): void
    {
        $writes = $this->writes();
        self::assertSame(1, $writes->requiredId('one'));
        self::assertSame(2, $writes->requiredId('two'));
        self::assertSame(1, $writes->upsert('one'));
    }

    public function testInsertKeyPropertyUsesLastInsertIdInGeneratedMapper(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-keyproperty-lastinsert.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $insert = $mapper->publicMethod('insertUser');

        self::assertStringContainsString('): int', $insert);
        self::assertStringContainsString('$result = $this->dataAccess->insertUser($user, $username, $uuid)', $insert);
        self::assertStringContainsString("\$value = \$result['lastInsertId'];", $insert);
        $this->assertStringContainsString(
            '\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey($user, \'id\', $cast);',
            $insert
        );
        self::assertFalse($mapper->hasMethod('assignKey'));

        self::assertFalse($dataAccess->hasMethod('__selectKeyForInsertUser'));
        self::assertStringNotContainsString('__selectKeyForInsertUser(', $dataAccess->publicMethod('insertUser'));
    }
}

final class KeyTag
{
    public ?int $id = null;
    public string $label = 'tag';
}

interface ReturningTagWrite
{
    public function saveRow(KeyTag $row): KeyTag;
}

interface KeyWrites
{
    public function save(KeyTag $result): int;
    public function saveReturning(KeyTag $value): int;
    public function saveRow(KeyTag $row): KeyTag;
    public function saveWithKey(KeyTag $data): int;
    public function trySave(KeyTag $tag): ?int;
    public function requiredId(string $label): int;
    public function upsert(string $label): int;
}

final class SetterTag
{
    private ?int $value = null;

    public function getId(): ?int
    {
        return $this->value;
    }

    public function setId(?int $value): void
    {
        $this->value = $value;
    }
}

interface SetterWriter
{
    public function save(SetterTag $tag): int;
}

interface NullableWriter
{
    public function save(?KeyTag $tag): int;
}

interface WrongTargetWriter
{
    public function save(SetterTag $tag): void;
}

interface MissingSetterWriter
{
    public function save(KeyTag $tag): int;
}

final class InvalidKeyTag
{
    public readonly int $fixed;
    public static ?int $shared = null;
}

interface InvalidKeyWriter
{
    public function save(InvalidKeyTag $tag): int;
}
