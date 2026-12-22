<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphLinkTest extends TestCase
{
    public function testLinkRelationsAreWiredIntoGraphs(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-link.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleLink/ExampleLinkMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $insertBlock = $mapper->publicMethod('insertUserGraph');
        $this->assertStringContainsString('$this->executeInsertUserDml(', $insertBlock);
        $this->assertStringContainsString('$this->executeLinkUserProjectDml(', $insertBlock);
        $insertPos = strpos($insertBlock, '$this->executeInsertUserDml(');
        $linkPos = strpos($insertBlock, '$this->executeLinkUserProjectDml(');
        $this->assertNotFalse($insertPos);
        $this->assertNotFalse($linkPos);
        $this->assertLessThan($linkPos, $insertPos);

        $updateBlock = $mapper->publicMethod('updateUserGraph');
        $this->assertStringContainsString('$this->executeUnlinkUserProjectsDml(', $updateBlock);
        $this->assertStringContainsString('$this->executeLinkUserProjectDml(', $updateBlock);
        $this->assertStringNotContainsString('$this->unlinkUserProject(', $updateBlock);
        $unlinkPos = strpos($updateBlock, '$this->executeUnlinkUserProjectsDml(');
        $linkPos = strpos($updateBlock, '$this->executeLinkUserProjectDml(');
        $this->assertNotFalse($unlinkPos);
        $this->assertNotFalse($linkPos);
        $this->assertLessThan($linkPos, $unlinkPos);

        $deleteBlock = $mapper->publicMethod('deleteUserGraph');
        $this->assertStringContainsString('$this->executeUnlinkUserProjectsDml(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        $this->assertStringNotContainsString('$this->unlinkUserProject(', $deleteBlock);
        $unlinkPos = strpos($deleteBlock, '$this->executeUnlinkUserProjectsDml(');
        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $this->assertNotFalse($unlinkPos);
        $this->assertNotFalse($deletePos);
        $this->assertLessThan($deletePos, $unlinkPos);
    }
}
