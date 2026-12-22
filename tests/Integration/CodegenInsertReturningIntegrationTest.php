<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenInsertReturningIntegrationTest extends TestCase
{
    public function testReturningWorksAfterDynamicValuesAndUpsertWithTerminators(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ReturnTags" interface="Test\Integration\ReturnTagMethods">
  <insert id="add" returning="id">
    INSERT INTO tags (id, label) VALUES (#{id},
      <choose><when test="label != null">#{label}</when><otherwise>NULL</otherwise></choose>
    );
  </insert>
  <insert id="put" upsert="pg" upsertConflict="id" upsertUpdate="label" returning="id">
    INSERT INTO tags (id, label) VALUES (#{id}, #{label});
  </insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
        $mapper = \Test\Generated\ReturnTags\ReturnTagsRegistry::create($clients, new SessionContext());
        self::assertSame(7, $mapper->add(7, 'before'));
        self::assertSame(8, $mapper->add(8, null));
        self::assertSame(7, $mapper->put(7, 'after'));
        self::assertSame(['after', null], array_column($db->select('SELECT label FROM tags ORDER BY id'), 'label'));
    }

    public function testInsertReturningUsesRowsInGeneratedMapper(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-returning.xml');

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

        self::assertStringContainsString('$result = $this->dataAccess->insertUser($user, $username, $uuid)', $insert);
        self::assertStringContainsString("\$row = \$result['rows'][0] ?? null;", $insert);
        $this->assertStringContainsString(
            '\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey($user, \'id\', $cast);',
            $insert
        );
        self::assertStringNotContainsString('lastInsertId', $insert);

        self::assertStringContainsString('RETURNING id', $dataAccess->publicMethod('insertUser'));
        self::assertFalse($dataAccess->hasMethod('__selectKeyForInsertUser'));
        self::assertStringNotContainsString('__selectKeyForInsertUser(', $dataAccess->publicMethod('insertUser'));
    }
}

interface ReturnTagMethods
{
    public function add(int $id, ?string $label): int;
    public function put(int $id, string $label): int;
}
