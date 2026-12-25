<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphDetachTest extends TestCase
{
    public function testDetachStatementIsCalledBeforeDelete(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-detach.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetach/ExampleDetachMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $deleteBlock = $mapper->publicMethod('deleteUserGraph');
        $this->assertStringContainsString('$this->executeDetachUserProjectsDml(', $deleteBlock);
        $this->assertStringContainsString('$this->executeDetachUserProjectDml(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        self::assertStringContainsString("context->invalidateWrite('Archetype\\\\Codegen\\\\Relations\\\\ExampleDetach\\\\User', \$__key, \$__tx)", $deleteBlock);
        self::assertStringContainsString('TransactionScope::activeHooks($__relationTx)', $deleteBlock);
        $this->assertStringContainsString(
            '$this->executeDetachUserProjectsDml($entity, \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'id\')',
            $deleteBlock
        );
        $detachPos = strpos($deleteBlock, '$this->executeDetachUserProjectsDml(');
        $detachChildPos = strpos($deleteBlock, '$this->executeDetachUserProjectDml(');
        $foreachPos = strpos($deleteBlock, 'foreach');
        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $this->assertNotFalse($detachPos);
        $this->assertNotFalse($detachChildPos);
        $this->assertNotFalse($foreachPos);
        $this->assertNotFalse($deletePos);
        $this->assertLessThan($deletePos, $detachPos);
        $this->assertLessThan($deletePos, $detachChildPos);
    }
}
