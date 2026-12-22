<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenMapperNameTest extends TestCase
{
    public function testMapperNameOverridesBaseName(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/mapper/mapper-name.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $this->assertSame('User', $mapping->mapper->getClassPrefix());

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();

        $this->assertArrayHasKey('App/V1/UserDataAccess.php', $files);
        $this->assertArrayHasKey('App/V1/UserObjectConstructor.php', $files);
        $this->assertArrayHasKey('App/V1/UserMapper.php', $files);
        $this->assertArrayHasKey('App/V1/UserRegistry.php', $files);
    }

    public function testMapperNameConflictFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/mapper/mapper-name-conflict.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInvalidMapperNamespaceFails(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="..\..\tmp\pwn">
  <resultMap id="UserMap" type="stdClass">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Invalid namespace");
        $parser->validateXml($xml);
    }

    public function testInvalidMapperNamespaceWithSemicolonInjectionFails(): void
    {
        $parser = new MappingCompiler();
        $xml = <<<'XML'
<mapper namespace="App\Safe;echo 123;">
  <resultMap id="UserMap" type="stdClass">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Invalid namespace");
        $parser->validateXml($xml);
    }

    public function testGeneratedFilesRejectUnsafeRelativeOutputPaths(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsafe output path');
        (new GeneratedFiles())->add('custom', [
            'First.php' => '<?php',
            '../../tmp/archetype-pwn.php' => '<?php echo 1;',
        ]);
    }
}
