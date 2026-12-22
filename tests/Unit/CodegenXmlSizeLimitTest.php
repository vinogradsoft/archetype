<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlDocument;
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
            self::assertSame(file_get_contents(__FILE__), MapperXmlDocument::readFile(__FILE__));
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

