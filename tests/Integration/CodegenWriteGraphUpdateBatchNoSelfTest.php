<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Relations\ExampleUpdateBatch\Project;
use Archetype\Codegen\Relations\ExampleUpdateBatch\User;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class CodegenWriteGraphUpdateBatchNoSelfTest extends TestCase
{
    public function testUpdateGraphIsGeneratedWithoutUpdateSelf(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-update-batch-no-self.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleUpdateBatch/ExampleUpdateBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateUserGraph');
        $this->assertStringContainsString('$this->updateProjectsBatch(', $updateBlock);
        $this->assertStringNotContainsString('updateUserSelf', $updateBlock);
        $this->assertStringNotContainsString('function updateUserSelf', $mapperCode);
    }

    /** @requires extension pdo_sqlite */
    public function testOnlyChildBatchUsesTheStatementTransaction(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents($this->rootPath('tests/fixtures/xml/write-graph/write-graph-update-batch-no-self.xml')));
        $draft->mapper->setClassPrefix('ChildrenOnly');
        $mapping = (new MappingCompiler())->compileDraft($draft);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, name TEXT)');
        $db->insert("INSERT INTO projects VALUES (2, 'before')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = \Archetype\Codegen\Relations\ExampleUpdateBatch\ChildrenOnlyRegistry::create($clients, new SessionContext());
        $registry = new MapperRegistry([User::class => $mapper], $mapper->sessionContext());
        $registry->getMapper(User::class);
        $user = new User();
        $project = new Project();
        MapperHelper::assignKey($user, 'id', 1);
        MapperHelper::assignKey($project, 'id', 2);
        MapperHelper::assignKey($project, 'name', 'after');
        MapperHelper::assignKey($user, 'projects', [$project]);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $mapper->updateGraph($user);
            self::assertSame('after', $db->select('SELECT name FROM projects')[0]['name']);
            self::assertSame(['name' => 'after'], $registry->getSnapshotMap()->get(Project::class, '2'));
        } finally {
            $tx->rollBack();
        }
        self::assertNull($registry->getSnapshotMap()->get(Project::class, '2'));
        self::assertSame('before', $db->select('SELECT name FROM projects')[0]['name']);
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
