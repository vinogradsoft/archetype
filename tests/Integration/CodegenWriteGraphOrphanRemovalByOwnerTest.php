<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphOrphanRemovalByOwnerTest extends TestCase
{
    public function testOrphanRemovalByOwnerMethodIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-orphan-removal-by-owner.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleOrphanRemovalByOwner/ExampleOrphanRemovalByOwnerMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $byOwnerBlock = $mapper->publicMethod('deleteUserProjectsOrphansByOwner');
        $this->assertStringContainsString('$this->executeDeleteProjectsByUserIdDml(', $byOwnerBlock);
        $this->assertStringContainsString("MapperHelper::readKey(\$owner, 'id')", $byOwnerBlock);

        $dispatchBlock = $mapper->publicMethod('removeOrphansByOwner');
        $this->assertStringContainsString(
            "if (\$owner::class === \\Archetype\\Codegen\\Relations\\ExampleOrphanRemovalByOwner\\User::class && \$relation === 'projects')",
            $dispatchBlock
        );
        $this->assertStringContainsString('$this->deleteUserProjectsOrphansByOwner($owner);', $dispatchBlock);
    }
}
