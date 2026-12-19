<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenMapperNameTest extends TestCase
{
    public function testMapperNameOverridesBaseName(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/mapper/mapper-name.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $this->assertSame('User', $mapping->mapper->getClassPrefix());

        $generator = new StubGenerator();
        $files = $generator->generate($mapping);

        $this->assertArrayHasKey('App/V1/UserDataAccess.php', $files);
        $this->assertArrayHasKey('App/V1/UserObjectConstructor.php', $files);
        $this->assertArrayHasKey('App/V1/UserMapper.php', $files);
        $this->assertArrayHasKey('App/V1/UserRegistry.php', $files);
    }

    public function testMapperNameConflictFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/mapper/mapper-name-conflict.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInvalidMapperNamespaceFails(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="..\..\tmp\pwn">
  <resultMap id="UserMap" type="stdClass">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Invalid namespace");
        $parser->parseString($xml);
    }

    public function testInvalidMapperNamespaceWithSemicolonInjectionFails(): void
    {
        $parser = new MapperXmlParser();
        $xml = <<<'XML'
<mapper namespace="App\Safe;echo 123;">
  <resultMap id="UserMap" type="stdClass">
    <id property="id" column="id"/>
  </resultMap>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Invalid namespace");
        $parser->parseString($xml);
    }

    public function testStubGeneratorRejectsUnsafeRelativeOutputPath(): void
    {
        $generator = new StubGenerator();
        $outDir = sys_get_temp_dir() . '/archetype-stub-safe-' . bin2hex(random_bytes(6));
        mkdir($outDir, 0775, true);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unsafe output path');
            $generator->writeFiles([
                'First.php' => '<?php',
                '../../tmp/archetype-pwn.php' => '<?php echo 1;',
            ], $outDir);
        } finally {
            try {
                self::assertFileDoesNotExist($outDir . '/First.php');
            } finally {
                @unlink($outDir . '/First.php');
                @rmdir($outDir);
            }
        }
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
