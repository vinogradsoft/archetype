<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Relations\ExampleUpdateBatch\ExampleUpdateBatchRegistry;
use Archetype\Codegen\Relations\ExampleUpdateBatch\Project;
use Archetype\Codegen\Relations\ExampleUpdateBatch\User;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenWriteGraphUpdateBatchTest extends TestCase
{
    public function testUpdateBatchIsCalledForOwnedCollections(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-update-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleUpdateBatch/ExampleUpdateBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $updateBlock = $mapper->publicMethod('updateUserGraph');
        $this->assertStringContainsString('$this->executeUpdateProjectsBatchDml(', $updateBlock);
        $this->assertStringContainsString('$this->updateUserSelf(', $updateBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$__rel\\d+\\s+as\\s+\\$__chunkItem\\d+\\b/', $updateBlock);

        $batchPos = strpos($updateBlock, '$this->executeUpdateProjectsBatchDml(');
        $selfPos = strpos($updateBlock, '$this->updateUserSelf(');
        $this->assertNotFalse($batchPos);
        $this->assertNotFalse($selfPos);
        $this->assertLessThan($selfPos, $batchPos);

        self::assertFalse($mapper->hasMethod('updateUserGraphFields'));
    }

    /** @requires extension pdo_sqlite */
    public function testUnsupportedFieldUpdateCannotWriteOwnedChildrenFirst(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-update-batch.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, name TEXT)');
        $db->insert('INSERT INTO users VALUES (1)');
        $db->insert("INSERT INTO projects VALUES (2, 'saved')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ExampleUpdateBatchRegistry::create($clients, new SessionContext());
        $user = new User();
        $project = new Project();
        MapperHelper::assignKey($user, 'id', 1);
        MapperHelper::assignKey($project, 'id', 2);
        MapperHelper::assignKey($project, 'name', 'changed');
        MapperHelper::assignKey($user, 'projects', [$project]);
        try {
            $mapper->updateGraph($user, ['name' => true]);
            self::fail('This parent has no fields parameter.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("Partial update requires 'fields'", $error->getMessage());
        }
        self::assertSame('saved', $db->select('SELECT name FROM projects')[0]['name']);
        $mapper->updateGraph($user);
        self::assertSame('changed', $db->select('SELECT name FROM projects')[0]['name']);
    }
}
