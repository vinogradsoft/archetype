<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenAssociationCollectionSelectCompositeIntegrationTest extends TestCase
{
    public function testCompositeSelectGeneratesMultiParamCalls(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-nested-select-composite.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('findUserByIdAndTenant', $mapperCode);
        $this->assertStringContainsString('serialize([', $mapperCode);
        $this->assertStringContainsString('$row[\'comment_user_id\']', $mapperCode);
        $this->assertStringContainsString('$row[\'comment_tenant_id\']', $mapperCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
