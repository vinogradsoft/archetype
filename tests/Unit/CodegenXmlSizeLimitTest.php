<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\MapperXmlFile;
use PHPUnit\Framework\TestCase;

/** @group security */
final class CodegenXmlSizeLimitTest extends TestCase
{
    public function testNonpositiveLimitUsesDefaultAndMaximumIntegerDoesNotOverflow(): void
    {
        $previous = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        try {
            foreach (['0', '-1', ''] as $value) {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . $value);
                self::assertSame(10_485_760, MapperXmlDocument::maxBytes());
            }
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . PHP_INT_MAX);
            self::assertSame(file_get_contents(__FILE__), MapperXmlFile::readFile(__FILE__));
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($previous === false ? '' : '=' . $previous));
        }
    }

    public function testFileLimitIsInclusiveInBytes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mapper-');
        self::assertIsString($file);
        $xml = '<mapper namespace="Demo"><select id="find" resultType="int">SELECT 1 /* я */</select></mapper>';
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . strlen($xml));
        try {
            file_put_contents($file, $xml);
            $parser = new MappingCompiler();
            self::assertSame('Demo', $parser->validateFile($file)->getNamespace());
            file_put_contents($file, $xml . ' ');
            clearstatcache(true, $file);
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage((strlen($xml) + 1) . ' bytes > ' . strlen($xml) . ' bytes');
            $parser->validateFile($file);
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($prev === false ? '' : '=' . $prev));
            unlink($file);
        }
    }

    /** @dataProvider includedPayloads */
    public function testIncludedPayloadIsCountedAcrossStatementsAtTheByteBoundary(
        string $part,
        int $partBytes,
        string $definitions = '',
    ): void {
        $xml = <<<XML
            <mapper namespace="Demo">
              <sql id="part">{$part}</sql>
              <sql id="twice"><include refid="part"/><include refid="part"/></sql>{$definitions}
              <select id="first" resultType="array">SELECT 1<include refid="twice"/></select>
              <select id="second" resultType="array">SELECT 2<include refid="twice"/></select>
            </mapper>
            XML;
        $limit = 4 * $partBytes;
        self::assertLessThan($limit, strlen($xml));
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        try {
            $compiler = new MappingCompiler();
            putenv("ARCHETYPE_MAPPER_MAX_XML_BYTES={$limit}");
            self::assertSame('Demo', $compiler->compileXml($xml)->mapper->getNamespace());
            self::assertSame('Demo', $compiler->validateXml($xml)->getNamespace());
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . ($limit - 1));
            $compiler->compileXml($xml);
            self::fail('Replaying an include must spend its full payload');
        } catch (MappingException $error) {
            self::assertStringContainsString('Expanded SQL includes exceed', $error->description);
            self::assertStringContainsString(($limit - 1) . ' bytes', $error->description);
            self::assertSame('twice', $error->fragmentId);
            self::assertSame('second', $error->statementId);
            self::assertSame(3, $error->xmlLine);
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($prev === false ? '' : '=' . $prev));
        }
    }

    public static function includedPayloads(): iterable
    {
        $sql = ' + 1 /* ' . str_repeat('я', 80) . ' */';
        yield 'text' => [$sql, strlen($sql)];
        yield 'decoded CDATA' => ['<![CDATA[' . $sql . ']]>', strlen($sql)];
        yield 'instruction' => ['<if test="flag">' . $sql . '</if>', strlen('iftestflag' . $sql)];
        yield 'nested reference in a branch' => [
            '<if test="flag"><!-- ignored --><include refid="term"/></if>',
            strlen('iftestflag' . $sql),
            '<sql id="term">' . $sql . '</sql>',
        ];
    }

    public function testAllProfilesAndTheSeparateSelectKeySpendTheSameIncludeBudget(): void
    {
        $part = ' /*' . str_repeat('x', 256) . '*/';
        $xml = <<<XML
            <mapper namespace="Demo">
              <sql id="part">{$part}</sql>
              <select id="read" resultType="int">SELECT 1<include refid="part"/></select>
              <select id="read" profile="pg" resultType="int">SELECT 2<include refid="part"/></select>
              <insert id="save">
                INSERT INTO items (id) VALUES (3)<include refid="part"/>
                <selectKey resultType="int">SELECT 3<include refid="part"/></selectKey>
              </insert>
            </mapper>
            XML;
        $limit = 4 * strlen($part);
        self::assertLessThan($limit, strlen($xml));
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        try {
            $compiler = new MappingCompiler();
            putenv("ARCHETYPE_MAPPER_MAX_XML_BYTES={$limit}");
            self::assertSame('pg', $compiler->compileXml($xml, profile: 'pg')->mapper->getStatement('read')->profile);
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . ($limit - 1));
            $compiler->compileXml($xml);
            self::fail('The selectKey reference should exceed the remaining budget');
        } catch (MappingException $error) {
            self::assertStringContainsString('Expanded SQL includes exceed', $error->description);
            self::assertSame('part', $error->fragmentId);
            self::assertSame('save', $error->statementId);
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($prev === false ? '' : '=' . $prev));
        }
    }

    public function testUnusedReferencesAreCheckedWithoutExpandingButBranchTextMustBeLexed(): void
    {
        $chunk = str_repeat('x', 128);
        $definitions = '<sql id="chunk"> /*' . $chunk . '*/</sql>'
            . '<sql id="many">' . str_repeat('<include refid="chunk"/>', 8) . '</sql>';
        $branch = '<sql id="unused"><if test="flag"><include refid="many"/></if></sql>';
        $head = '<mapper namespace="Demo">' . $definitions;
        $tail = '<select id="read" resultType="array">SELECT 1</select></mapper>';
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        try {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . strlen($head . $branch . $tail));
            $compiler = new MappingCompiler();
            self::assertSame('Demo', $compiler->compileXml($head . $tail)->mapper->getNamespace());
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('Expanded SQL includes exceed');
            $compiler->compileXml($head . $branch . $tail);
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($prev === false ? '' : '=' . $prev));
        }
    }

    public function testUnusedInstructionChecksAreIndependentOfDefinitionOrder(): void
    {
        $chunk = '<sql id="text"> /*' . str_repeat('x', 400) . '*/</sql>';
        $inner = '<sql id="inner"><if test="flag"><include refid="text"/><include refid="text"/></if></sql>';
        $outer = '<sql id="outer"><if test="flag"><include refid="inner"/></if></sql>';
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        try {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=1024');
            foreach (['', '<include refid="text"/>'] as $use) {
                $query = '<select id="read" resultType="array">SELECT 1' . $use . '</select>';
                foreach ([$outer . $inner . $chunk, $chunk . $inner . $outer] as $definitions) {
                    $xml = '<mapper namespace="Demo">' . $definitions . $query . '</mapper>';
                    self::assertSame('Demo', (new MappingCompiler())->compileXml($xml)->mapper->getNamespace());
                }
            }
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($prev === false ? '' : '=' . $prev));
        }
    }

    public function testParserRejectsOversizedMapperXml(): void
    {
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=10');

        try {
            $parser = new MappingCompiler();

            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('exceeds max size');

            $parser->validateXml('<mapper namespace="X"><select id="a">SELECT 1</select></mapper>');
        } finally {
            if ($prev === false) {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
            } else {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . $prev);
            }
        }
    }
}

