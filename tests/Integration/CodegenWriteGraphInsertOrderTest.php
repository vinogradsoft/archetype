<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphInsertOrderTest extends TestCase
{
    public function testInsertOrderAffectsGraphMethods(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-insert-order.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleInsertOrder/ExampleInsertOrderMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $insertBlock = $mapper->publicMethod('insertParentEntityGraph');
        $this->assertStringContainsString('$this->insertChildGraph(', $insertBlock);
        $this->assertStringContainsString('$this->insertAfterChildGraph(', $insertBlock);
        $this->assertStringContainsString('$this->executeInsertParentDml(', $insertBlock);
        $childPos = strpos($insertBlock, '$this->insertChildGraph(');
        $parentPos = strpos($insertBlock, '$this->executeInsertParentDml(');
        $afterPos = strpos($insertBlock, '$this->insertAfterChildGraph(');
        $this->assertNotFalse($childPos);
        $this->assertNotFalse($parentPos);
        $this->assertNotFalse($afterPos);
        $this->assertLessThan($parentPos, $childPos);
        $this->assertGreaterThan($parentPos, $afterPos);

        $updateBlock = $mapper->publicMethod('updateParentEntityGraph');
        $this->assertStringContainsString('$this->updateChildGraph(', $updateBlock);
        $this->assertStringContainsString('$this->updateAfterChildGraph(', $updateBlock);
        $this->assertStringContainsString('$this->updateParentEntitySelf(', $updateBlock);
        $updateChildPos = strpos($updateBlock, '$this->updateChildGraph(');
        $updateParentPos = strpos($updateBlock, '$this->updateParentEntitySelf(');
        $updateAfterPos = strpos($updateBlock, '$this->updateAfterChildGraph(');
        $this->assertNotFalse($updateChildPos);
        $this->assertNotFalse($updateParentPos);
        $this->assertNotFalse($updateAfterPos);
        $this->assertLessThan($updateParentPos, $updateChildPos);
        $this->assertGreaterThan($updateParentPos, $updateAfterPos);

        $deleteBlock = $mapper->publicMethod('deleteParentEntityGraph');
        $this->assertStringContainsString('$this->deleteChildGraph(', $deleteBlock);
        $this->assertStringContainsString('$this->deleteAfterChildGraph(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteParent(', $deleteBlock);
        $childDeletePos = strpos($deleteBlock, '$this->deleteChildGraph(');
        $parentDeletePos = strpos($deleteBlock, '$this->dataAccess->deleteParent(');
        $afterDeletePos = strpos($deleteBlock, '$this->deleteAfterChildGraph(');
        $this->assertNotFalse($childDeletePos);
        $this->assertNotFalse($parentDeletePos);
        $this->assertNotFalse($afterDeletePos);
        $this->assertLessThan($parentDeletePos, $afterDeletePos);
    }
}
