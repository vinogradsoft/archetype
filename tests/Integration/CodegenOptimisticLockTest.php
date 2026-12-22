<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenOptimisticLockTest extends TestCase
{
    public function testOptimisticLockAddsRowCountCheck(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/examples/optimistic-lock.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleOptimistic/ExampleOptimisticMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $block = $mapper->publicMethod('updateUserSelf');
        $this->assertStringContainsString('$this->dataAccess->updateUser', $block);
        $this->assertStringContainsString('rowCount', $block);
        $this->assertStringContainsString('OptimisticLockException', $block);
        $this->assertStringContainsString('$__version', $block);
        $this->assertStringContainsString('+ 1', $block);
    }
}
