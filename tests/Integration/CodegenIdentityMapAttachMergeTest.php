<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\PdoClient;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class KeyExample
{
    public int|string|null $bucket = 'A';
    public int|string|null $id;
    public string $name;
}

interface KeyRows
{
    public function rows(): array;
}

interface KeyExamples
{
    public function find(string $id): KeyExample;
    public function rename(KeyExample $__bound): int;
}

final class CodegenIdentityMapAttachMergeTest extends TestCase
{
    public function testInvalidRawIdCannotReuseOrReplaceAManagedRow(): void
    {
        foreach (['RawSimple' => '', 'RawCompound' => '<id property="bucket" column="bucket"/>'] as $prefix => $extra) {
            $mapping = (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}" interface="Test\Integration\KeyRows">
                  <resultMap id="Record" type="Test\Integration\KeyExample">
                    <id property="id" column="id" cast="int"/>{$extra}
                    <result property="name" column="name"/>
                  </resultMap>
                  <select id="rows" resultMap="Record">SELECT id, bucket, name FROM records</select>
                </mapper>
                XML);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $id = '1';
            $db = $this->createMock(Client::class);
            $db->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
            $db->method('select')->willReturnCallback(static function () use (&$id): array {
                return [['id' => $id, 'bucket' => 'A', 'name' => 'first']];
            });
            $clients = new ClientRegistry();
            $clients->register('default', static fn() => $db);
            $context = new SessionContext();
            $mapper = ($mapping->symbols->registry)::create($clients, $context);
            $original = $mapper->rows()[0];
            $original->name = 'pending';
            $key = IdentityKey::encode($extra === '' ? 1 : ['A', 1]);
            $snapshot = $context->snapshotMap->get(KeyExample::class, $key);
            foreach ([true, false, 1.0, 1.25, [1], new \stdClass(), STDIN, new class implements \Stringable {
                public function __toString(): string { return '1'; }
            }] as $id) {
                try {
                    $mapper->rows();
                } catch (\UnexpectedValueException $e) {
                    self::assertSame($original, $context->identityMap->get(KeyExample::class, $key));
                    self::assertSame($snapshot, $context->snapshotMap->get(KeyExample::class, $key));
                    continue;
                }
                self::fail('Accepted raw ID of type ' . get_debug_type($id));
            }
            $id = 1;
            self::assertSame($original, $mapper->rows()[0]);
            self::assertSame('pending', $original->name);
        }
    }

    public function testUnassignedIntegerIdCannotLeaveAStaleLookupForTheStringZero(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="KeyWrites" interface="Test\Integration\KeyExamples">
              <resultMap id="Record" type="Test\Integration\KeyExample" update="rename">
                <id property="id" column="id" cast="string"/>
                <result property="name" column="label"/>
              </resultMap>
              <writeMap id="Write" type="Test\Integration\KeyExample">
                <field property="id" column="id" write="never"/>
                <field property="name" column="label" write="update"/>
              </writeMap>
              <select id="find" resultMap="Record" lookup="primaryKey">
                SELECT id, label FROM records WHERE id = #{id}
              </select>
              <update id="rename" writeMap="Write" writeParam="__bound">
                UPDATE records SET label = #{label} WHERE id = #{id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE records (id TEXT PRIMARY KEY, label TEXT)');
        $db->insert("INSERT INTO records VALUES ('0', 'original')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $context = new SessionContext();
        $registry = $mapping->symbols->registry;
        $mapper = $registry::create($clients, $context);
        $object = $mapper->find('0');
        $object->name = 'managed';
        self::assertSame(1, $mapper->rename($object));
        self::assertSame($object, $mapper->find('0'));
        self::assertSame(['name' => 'managed'], $context->snapshotMap->get(KeyExample::class, '0'));

        $other = clone $object;
        $other->id = 0;
        $other->name = 'detached';
        self::assertSame(1, $mapper->rename($other));
        self::assertSame('detached', $db->select('SELECT label FROM records')[0]['label']);
        self::assertNull($context->snapshotMap->get(KeyExample::class, '0'));
        self::assertSame('detached', $mapper->find('0')->name);
        $other->name = 'graph';
        $mapper->updateGraph($other);
        self::assertNull($context->snapshotMap->get(KeyExample::class, '0'));
        self::assertSame('graph', $mapper->find('0')->name);
    }

    public function testGeneratedKeyExpressionsAndRuntimeAgreeOnMissingAndZeroIds(): void
    {
        foreach (['SimpleKey' => '', 'CompoundKey' => '<id property="bucket" column="bucket"/>'] as $prefix => $extra) {
            $mapping = (new MappingCompiler())->compileXml(<<<XML
                <mapper namespace="Test\Integration" classPrefix="{$prefix}">
                  <resultMap id="Record" type="Test\Integration\KeyExample">
                    <id property="id" column="id"/>{$extra}
                  </resultMap>
                </mapper>
                XML);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $registry = $mapping->symbols->registry;
            foreach ([null, '', 0, '0', '001', 'a:b'] as $id) {
                $context = new SessionContext();
                $mapper = $registry::create(new ClientRegistry(), $context);
                $entity = new KeyExample();
                $entity->id = $id;
                $key = IdentityKey::encode($extra === '' ? $id : ['A', $id]);
                try {
                    $mapper->attach($entity);
                    self::assertNotNull($key);
                    self::assertSame($entity, $context->identityMap->get(KeyExample::class, $key));
                } catch (\RuntimeException $error) {
                    self::assertNull($key);
                    self::assertStringContainsString('without id key', $error->getMessage());
                    self::assertSame([], $context->identityMap->getAll());
                }
            }
        }
    }

    public function testAttachAndMergeAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        self::assertStringContainsString('identityStore->put', $mapper->publicMethod('attachUser'));
        self::assertStringContainsString('identityStore->put', $mapper->publicMethod('mergeUser'));
        self::assertStringContainsString("'username' =>", $mapper->publicMethod('snapshotUser'));
    }

    public function testMergeUsesIdentityMap(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $mergeBlock = $mapper->publicMethod('mergeUser');
        $this->assertStringContainsString('identityStore->managedForWrite', $mergeBlock);
        $this->assertStringContainsString('return $__existing', $mergeBlock);
        $this->assertStringContainsString('identityStore->put', $mergeBlock);
    }

    public function testAttachDetectsIdentityConflict(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $attachBlock = $mapper->publicMethod('attachUser');
        $this->assertStringContainsString('identityStore->managedForWrite', $attachBlock);
        $this->assertStringContainsString('!== $entity', $attachBlock);
        $this->assertStringContainsString('Identity map already has a different instance.', $attachBlock);
    }
}
