<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphIntegrationTest extends TestCase
{
    public function testWriteGraphMethodsAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-crud-links.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleCrud/ExampleCrudMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('function insertUserGraph', $mapperCode);
        $this->assertStringContainsString('function updateUserSelf', $mapperCode);
        $this->assertStringContainsString('function deleteUserGraph', $mapperCode);

        // New interface methods
        $this->assertStringContainsString('function insertGraph(object $entity)', $mapperCode);
        $this->assertStringContainsString('function updateGraph(object $entity, ?array $fields = null)', $mapperCode);
        $this->assertStringContainsString('function deleteGraph(object $entity)', $mapperCode);
        $this->assertStringContainsString('function removeOrphans(object $owner, string $relation, iterable $items)', $mapperCode);
        $this->assertStringContainsString('function removeOrphansByOwner(object $owner, string $relation)', $mapperCode);
        $this->assertStringContainsString('function extractId(object $entity)', $mapperCode);
        $this->assertStringContainsString('function persistMissingIdPolicy(object $entity)', $mapperCode);
        $this->assertStringContainsString('function snapshotEntity(object $entity)', $mapperCode);
        $this->assertStringContainsString('function supportsFieldUpdate(object $entity)', $mapperCode);
        $this->assertStringContainsString('function updateFieldsAllowlist(object $entity)', $mapperCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
