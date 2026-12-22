<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenSnapshotWriteMapTest extends TestCase
{
    public function testSnapshotUsesWriteMapUpdateFields(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-update-allowlist.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Allowlist/ExampleAllowlist/ExampleAllowlistMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $block = $mapper->publicMethod('snapshotUser');
        $this->assertStringContainsString("'name' =>", $block);
        $this->assertStringContainsString("'email' =>", $block);
        $this->assertStringNotContainsString("'status' =>", $block);
        $this->assertStringNotContainsString("'id' =>", $block);
    }
}
