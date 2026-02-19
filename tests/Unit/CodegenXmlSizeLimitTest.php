<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenXmlSizeLimitTest extends TestCase
{
    public function testParserRejectsOversizedMapperXml(): void
    {
        $prev = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=10');

        try {
            $parser = new MapperXmlParser();

            $this->expectException(MapperParseException::class);
            $this->expectExceptionMessage('exceeds max size');

            $parser->parseString('<mapper namespace="X"><select id="a">SELECT 1</select></mapper>');
        } finally {
            if ($prev === false) {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
            } else {
                putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=' . $prev);
            }
        }
    }
}

